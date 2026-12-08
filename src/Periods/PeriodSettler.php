<?php

namespace Elcreator\aFinaSubscriptions\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Subscriptions\AllocationConflictException;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFinaSubscriptions\Events\AllowanceContract;
use Elcreator\aFinaSubscriptions\Orders\OrderRef;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrder;
use Elcreator\aFinaSubscriptions\Orders\PeriodOrders;
use Elcreator\aFinaSubscriptions\Plans\Plan;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Paid periods (afsub_periods): one row per paid invoice, unique by connection and invoice, then its order, the
 * aFina allocation that publishes the held PaymentCaptured, and the allowances of the period. Runs inside the
 * caller's transaction, after the member and subscription locks; the period row is locked last.
 *
 * Statuses: `unlinked` (no subscription known yet), `allocated` (order written and allocated), `no_charge` (a
 * zero invoice: nothing to allocate), `attention` (nothing written; see the attention code). Only `allocated` and
 * `no_charge` count as paid: unknown plans, other currencies and allocation conflicts give no access.
 */
final class PeriodSettler
{
    public const TABLE = 'afsub_periods';
    public const GRANTS = 'afsub_grants';

    public const UNLINKED = 'unlinked';
    public const ALLOCATED = 'allocated';
    public const NO_CHARGE = 'no_charge';
    public const ATTENTION = 'attention';
    public const SETTLED = [self::ALLOCATED, self::NO_CHARGE, self::ATTENTION];
    /** Periods that pay for access, unless their money is due back (refund_status). */
    public const ACCEPTED = [self::ALLOCATED, self::NO_CHARGE];

    /** refund_status of a period whose money a grace-end cancel left without access; R02 refunds it. */
    public const REFUND_DUE = 'refund_due';
    /**
     * Operator alert, metadata only: a payment arrived for a subscription the grace-end cancel ended. Payload:
     * period_id, subscription_id, environment, reason, grace_until, at.
     */
    public const RECOVERED_AFTER_GRACE_CANCEL = 'afsub.RecoveredAfterGraceCancel';

    public function __construct(
        private PlanCatalog $plans,
        private PriceRefs $prices,
        private SubscriptionStore $subscriptions,
        private PeriodOrders $orders,
        private SubscriptionInvoices $invoices,
        private Consents $consents,
        private EventPublisher $publisher,
        private Settings $settings,
        private Clock $clock,
    ) {
    }

    /**
     * Records the paid invoice of a SubscriptionInvoicePaid once and locks its row.
     *
     * @return array{0: object, 1: bool} the locked row and whether this call created it
     */
    public function record(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $now = Carbon::now();
        $created = DB::table(self::TABLE)->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'environment' => (string) $p['environment'],
            'connection_id' => (string) $event->connection_id,
            'invoice_ref' => (string) $p['invoice_id'],
            'subscription_ref' => (string) $p['subscription_id'],
            'subscription_id' => null,
            'billing_reason' => (string) $p['billing_reason'],
            'period_start' => Time::canonical($p['period_start'] ?? null),
            'period_end' => Time::canonical($p['period_end'] ?? null),
            'plan_code' => null,
            'price_ref' => (string) ($p['price_ref'] ?? ''),
            'amount_minor' => (int) $p['amount_minor'],
            'currency' => (string) $p['currency'],
            'payment_id' => (string) $p['payment_id'],
            'paid_at' => (string) $p['paid_at'],
            'status' => self::UNLINKED,
            'event_id' => $event->event_id,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;

        $row = DB::table(self::TABLE)->where('connection_id', (string) $event->connection_id)->where('invoice_ref', (string) $p['invoice_id'])
            ->lockForUpdate()->first();

        return [$row, $created];
    }

    /**
     * What the accepted periods of a subscription pay for: whether there is one, the end of their coverage, whether
     * a period from that end on arrived and was not accepted, and the plan of the latest accepted period counted.
     *
     * Coverage is contiguous: accepted periods that touch or overlap form a run, and only the run of the provider's
     * current period counts (see currentRun(); the first run while no current period is known). It ends at the first
     * gap, so an accepted period after one that was not accepted pays for nothing until the provider's current period
     * reaches it. A period without an end covers the provider's current period; without that either, it is open-ended.
     *
     * @return array{0: bool, 1: ?string, 2: bool, 3: ?string}
     */
    public function coverage(object $subscription): array
    {
        $periods = DB::table(self::TABLE)->where('subscription_id', $subscription->id)->whereIn('status', [...self::ACCEPTED, self::ATTENTION])
            ->orderBy('id')->get();
        $start = static fn (object $p): string => (string) ($p->period_start ?? $p->paid_at);
        $accepted = $periods->filter(static fn ($p) => in_array($p->status, self::ACCEPTED, true) && $p->refund_status === null)
            ->sortBy(static fn ($p) => $start($p) . sprintf('|%020d', $p->id))->values();

        if ($accepted->isEmpty()) {
            return [false, null, false, null];
        }

        /** @var list<array{start: string, end: ?string, latest: object}> $runs */
        $runs = [];

        foreach ($accepted as $period) {
            $end = $period->period_end ?? $subscription->current_period_end;
            $end = $end === null ? null : (string) $end;
            $last = count($runs) - 1;

            // A null end is unbounded: an open-ended run takes every later period, and one joining it opens it.
            if ($last >= 0 && ($runs[$last]['end'] === null || strcmp($start($period), $runs[$last]['end']) <= 0)) {
                $runs[$last]['end'] = $end === null || $runs[$last]['end'] === null ? null : max($runs[$last]['end'], $end);
                $runs[$last]['latest'] = $period;
            } else {
                $runs[] = ['start' => $start($period), 'end' => $end, 'latest' => $period];
            }
        }

        $run = $this->currentRun($runs, $subscription->current_period_start === null ? null : (string) $subscription->current_period_start,
            $subscription->current_period_end === null ? null : (string) $subscription->current_period_end);

        if ($run === null) {
            return [false, null, false, null]; // accepted periods only after the current one, which nothing paid for
        }

        $until = $run['end'];
        $refused = $until !== null && $periods->contains(static fn ($p) => $p->status === self::ATTENTION && strcmp($start($p), $until) >= 0);

        return [true, $until, $refused, $run['latest']->plan_code];
    }

    /**
     * The run that pays for the provider's current period [$current, $currentEnd): the one holding its start, else
     * the latest that ended before it, else the first that starts within it (a period without a start starts when
     * it was paid). None when every run starts after the current period.
     *
     * @param non-empty-list<array{start: string, end: ?string, latest: object}> $runs in order of start
     * @return array{start: string, end: ?string, latest: object}|null
     */
    private function currentRun(array $runs, ?string $current, ?string $currentEnd): ?array
    {
        if ($current === null) {
            return $runs[0];
        }

        $before = null;
        $within = null;

        foreach ($runs as $run) {
            if (strcmp($run['start'], $current) <= 0 && ($run['end'] === null || strcmp($current, $run['end']) < 0)) {
                return $run;
            }

            if ($run['end'] !== null && strcmp($run['end'], $current) <= 0) {
                $before = $run;
            }

            if ($within === null && $currentEnd !== null && strcmp($run['start'], $current) > 0 && strcmp($run['start'], $currentEnd) < 0) {
                $within = $run;
            }
        }

        return $before ?? $within;
    }

    /**
     * Marks the accepted periods of a subscription paid from $since on as refund_due, e.g. the recovery a grace-end
     * cancel overtook. Returns how many were marked.
     */
    public function flagRefunds(int $subscriptionId, string $since, string $reason): int
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->whereIn('status', self::ACCEPTED)->whereNull('refund_status')
            ->where('paid_at', '>=', $since)->update(['refund_status' => self::REFUND_DUE, 'refund_reason' => $reason, 'allowance_pending' => false,
                'updated_at' => Carbon::now()]);
    }

    /**
     * Grants the allowances deferred while a grace-end cancel was claimed, once the claim resolved without a refund.
     * Runs in the caller's transaction, after the subscription lock. Returns the kinds granted.
     *
     * @return list<string>
     */
    public function grantPending(object $subscription): array
    {
        $granted = [];
        $periods = DB::table(self::TABLE)->where('subscription_id', $subscription->id)->where('allowance_pending', true)->whereNull('refund_status')
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($periods as $period) {
            $period = $this->write($period, ['allowance_pending' => false]);
            $plan = $this->plans->get($period->plan_code);
            $granted = [...$granted, ...($plan === null ? [] : $this->grant($period, $subscription, $plan))];
        }

        return $granted;
    }

    /** Whether a payment from $since on was accepted and is kept, e.g. a recovery after the subscription went past due. */
    public function paidSince(int $subscriptionId, string $since): bool
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->whereIn('status', self::ACCEPTED)->whereNull('refund_status')
            ->where('paid_at', '>=', $since)->exists();
    }

    /**
     * Fires RECOVERED_AFTER_GRACE_CANCEL once per refund_due period, outside any transaction. The flag itself stays
     * until R02 refunds the period; the tick counts it.
     */
    public function alertRefunds(int $limit = 100): int
    {
        if (DB::transactionLevel() > 0) {
            return 0;
        }

        $count = 0;
        $rows = DB::table(self::TABLE . ' as p')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'p.subscription_id')
            ->where('p.refund_status', self::REFUND_DUE)->whereNull('p.refund_alerted_at')->orderBy('p.id')->limit($limit)
            ->get(['p.id', 'p.uuid', 'p.environment', 'p.refund_reason', 's.uuid as subscription_uuid', 's.grace_cancel_window']);

        foreach ($rows as $row) {
            $now = $this->clock->now();

            if (DB::table(self::TABLE)->where('id', $row->id)->whereNull('refund_alerted_at')->update(['refund_alerted_at' => $now]) !== 1) {
                continue;
            }

            SoftEvents::fire(self::RECOVERED_AFTER_GRACE_CANCEL, [
                'period_id' => (string) $row->uuid,
                'subscription_id' => (string) $row->subscription_uuid,
                'environment' => (string) $row->environment,
                'reason' => (string) $row->refund_reason,
                'grace_until' => $row->grace_cancel_window,
                'at' => $now,
            ]);
            $count++;
        }

        return $count;
    }

    /** Periods whose money is due back and not refunded yet. */
    public function refundsDue(): int
    {
        return DB::table(self::TABLE)->where('refund_status', self::REFUND_DUE)->count();
    }

    /** @return list<object> unlinked periods of a provider subscription, locked */
    public function waiting(string $connectionId, string $subscriptionRef): array
    {
        return DB::table(self::TABLE)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)
            ->where('status', self::UNLINKED)->orderBy('id')->lockForUpdate()->get()->all();
    }

    /**
     * Settles a locked period for the locked subscription: order, allocation, allowances. Returns the subscription
     * as written (its paid count may rise) and a short receipt.
     *
     * @return array{0: object, 1: array<string, mixed>}
     */
    public function settle(object $period, object $subscription): array
    {
        if (in_array($period->status, self::SETTLED, true)) {
            return [$subscription, ['period' => $period->status]];
        }

        $plan = $period->price_ref !== ''
            ? $this->prices->planFor((string) $period->price_ref, (string) $period->connection_id, (string) $period->environment)
            : $this->plans->get($subscription->plan_code);
        $attention = match (true) {
            $plan === null => 'unknown_price',
            $plan->currency !== $period->currency => 'currency_mismatch',
            default => null,
        };

        if ($attention !== null) {
            $this->write($period, ['subscription_id' => $subscription->id, 'plan_code' => $plan?->code, 'status' => self::ATTENTION, 'attention' => $attention]);

            return [$subscription, ['period' => self::ATTENTION, 'attention' => $attention]];
        }

        $changes = ['subscription_id' => $subscription->id, 'plan_code' => $plan->code];

        if ((int) $period->amount_minor === 0) {
            $changes['status'] = self::NO_CHARGE;
        } else {
            try {
                // A savepoint: a conflict undoes the order written for it, and the period is still recorded.
                [$ref, $allocation] = DB::transaction(function () use ($period, $subscription, $plan) {
                    $ref = $this->orders->create($this->order($period, $subscription, $plan));

                    return [$ref, $this->invoices->allocate((string) $period->connection_id, (string) $period->invoice_ref, $ref->source, $ref->type, $ref->id)];
                });
            } catch (AllocationConflictException) {
                // E.g. a refund made in the provider's dashboard already allocated the held payment.
                $this->write($period, $changes + ['status' => self::ATTENTION, 'attention' => 'allocation_conflict']);

                return [$subscription, ['period' => self::ATTENTION, 'attention' => 'allocation_conflict']];
            }

            /** @var OrderRef $ref */
            $changes += ['status' => self::ALLOCATED, 'order_source' => $ref->source, 'order_type' => $ref->type, 'order_id' => $ref->id,
                'allocation' => $allocation->status];
            $this->consents->linkOrder((int) $subscription->id, $ref->source, $ref->id);
        }

        // Paid after the grace-end cancel ended the subscription: no access for it, the money is due back.
        $window = $subscription->grace_cancel_status === 'requested' ? $subscription->grace_cancel_window : null;

        if ($window !== null && strcmp((string) $period->paid_at, (string) $window) >= 0) {
            $changes += ['refund_status' => self::REFUND_DUE, 'refund_reason' => 'paid_after_grace_cancel'];
        } elseif ($subscription->grace_cancel_status === 'claimed') {
            // The cancel may still overtake this payment: its allowance waits for the claim (grantPending()).
            $changes['allowance_pending'] = true;
        }

        $period = $this->write($period, $changes);
        // The first accepted period starts access: its confirmation is due, in this transaction.
        $this->consents->due((int) $subscription->id);
        $subscription = $this->subscriptions->update($subscription, [
            'paid_periods' => (int) $subscription->paid_periods + 1,
            'last_paid_at' => max((string) $subscription->last_paid_at, (string) $period->paid_at),
            'failing_since' => $subscription->failing_since !== null && strcmp((string) $period->paid_at, (string) $subscription->failing_since) >= 0
                ? null : $subscription->failing_since,
            // A payment while the grace-end cancel is claimed is a recovery: the claim no longer stands.
            'grace_cancel_status' => $subscription->grace_cancel_status === 'claimed' ? 'superseded' : $subscription->grace_cancel_status,
        ]);
        $granted = ($period->refund_status ?? null) === null && !($changes['allowance_pending'] ?? false) ? $this->grant($period, $subscription, $plan) : [];

        return [$subscription, array_filter(['period' => $period->status, 'order_id' => $period->order_id, 'allowances' => $granted ?: null])];
    }

    /** Publishes AllowanceGranted once per subscription, kind and period end; returns the kinds granted. */
    private function grant(object $period, object $subscription, Plan $plan): array
    {
        $reasons = $this->settings->allowancesOnUpdate ? ['create', 'cycle', 'update'] : ['create', 'cycle'];

        if ($plan->allowances === [] || !in_array($period->billing_reason, $reasons, true)
            || $period->period_start === null || $period->period_end === null || strcmp((string) $period->period_end, (string) $period->period_start) <= 0) {
            return [];
        }

        $granted = [];

        foreach ($plan->allowances as $kind => $quantity) {
            $event = AllowanceContract::event([
                'allowance_id' => AllowanceContract::allowanceId((string) $period->uuid, $kind),
                'environment' => (string) $period->environment,
                'local_user_id' => (string) $subscription->local_user_id,
                'allowance' => $kind,
                'quantity' => $quantity,
                'period_start' => (string) $period->period_start,
                'period_end' => (string) $period->period_end,
                'subscription_id' => (string) $subscription->uuid,
                'plan_ref' => $plan->code,
            ], (string) $subscription->uuid, (string) $period->connection_id, (string) $period->paid_at, (string) $period->event_id);

            $now = Carbon::now();
            $inserted = DB::table(self::GRANTS)->insertOrIgnore([
                'allowance_id' => $event->payload['allowance_id'],
                'subscription_id' => $subscription->id,
                'period_id' => $period->id,
                'kind' => $kind,
                'quantity' => $quantity,
                'period_end' => (string) $period->period_end,
                'event_id' => $event->event_id,
                'created_at' => $now,
                'updated_at' => $now,
            ]) > 0;

            if ($inserted) {
                $this->publisher->publish($event);
                $granted[] = $kind;
            }
        }

        return $granted;
    }

    private function order(object $period, object $subscription, Plan $plan): PeriodOrder
    {
        $consent = $this->consents->forSubscription((int) $subscription->id);

        return new PeriodOrder(
            (string) $period->uuid,
            (string) $period->environment,
            (string) $period->connection_id,
            (string) $period->invoice_ref,
            (string) $subscription->uuid,
            (string) $subscription->local_user_id,
            $plan,
            (string) $period->billing_reason,
            $period->period_start,
            $period->period_end,
            (int) $period->amount_minor,
            (string) $period->currency,
            $consent === null ? null : ['mode' => $consent['mode'], 'accepted_at' => $consent['accepted_at'], 'text_version' => $consent['text_version'],
                'period_days' => $consent['period_days']],
        );
    }

    /** @param array<string, mixed> $changes */
    private function write(object $period, array $changes): object
    {
        DB::table(self::TABLE)->where('id', $period->id)->update($changes + ['updated_at' => Carbon::now()]);
        $next = clone $period;

        foreach ($changes as $column => $value) {
            $next->$column = $value;
        }

        return $next;
    }
}

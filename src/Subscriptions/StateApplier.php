<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\State\StateMachine;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The single writer of subscription state: applies the kernel's subscription events and the passing of
 * deadlines. Each change locks the member, then the subscription (then its periods), writes, re-derives the
 * status and lets Members publish a level change, all in one transaction with the outbox.
 *
 * - SubscriptionChanged applies only above the stored kernel revision; an older or repeated one changes nothing.
 * - SubscriptionInvoicePaid is recorded once per connection and invoice; one for a subscription not known yet waits
 *   as `unlinked` and is settled when the subscription is linked (by provider id or the local reference).
 * - SubscriptionInvoiceFailed moves the start of the grace window back to the first failed attempt. One for a
 *   subscription not known yet is held in afsub_failures and applied when the subscription is linked.
 */
final class StateApplier
{
    public const FAILURES = 'afsub_failures';
    /** How long a grace-end cancel claim holds; one left by a process that stopped can be taken again after it. */
    public const GRACE_CLAIM_MINUTES = 10;

    public function __construct(
        private PriceRefs $prices,
        private SubscriptionStore $store,
        private Members $members,
        private PeriodSettler $periods,
        private Settings $settings,
        private Clock $clock,
        private PlanCatalog $plans,
        private Checkouts $checkouts,
        private Consents $consents,
    ) {
    }

    /** @return array<string, mixed> receipt */
    public function changed(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $connectionId = (string) $event->connection_id;
        $ref = (string) $p['subscription_id'];
        $row = $this->linkable($this->store->resolve($connectionId, $ref, $p['local_ref'] ?? null), $connectionId, $ref, (string) $p['environment']);

        if (!is_object($row)) {
            return ['skipped' => $row];
        }

        $receipt = DB::transaction(function () use ($event, $p, $connectionId, $ref, $row) {
            $member = $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $this->store->lock((int) $row->id);
            $revision = (int) $p['revision'];

            if ($revision <= (int) $row->kernel_revision) {
                return ['skipped' => 'stale', 'revision' => (int) $row->kernel_revision];
            }

            $row = $this->applyHeldFailures($row, $connectionId, $ref);
            $environment = (string) $row->environment;
            $status = (string) $p['status'];
            $plan = $this->prices->planFor((string) $p['price_ref'], $connectionId, $environment);
            $pending = is_array($p['pending_change'] ?? null) ? $p['pending_change'] : null;
            $pendingPlan = $pending === null ? null : $this->prices->planFor((string) $pending['price_ref'], $connectionId, $environment);
            [$pastDueSince, $graceUntil, $failing] = $this->grace($row, $status, (string) $p['observed_at']);
            $linking = $row->subscription_ref === null;

            $row = $this->store->update($row, [
                'subscription_ref' => $ref,
                'provider_status' => $status,
                'price_ref' => (string) $p['price_ref'],
                'plan_code' => $plan?->code,
                'current_period_start' => Time::canonical($p['current_period_start'] ?? null),
                'current_period_end' => Time::canonical($p['current_period_end'] ?? null),
                'cancel_at_period_end' => (bool) $p['cancel_at_period_end'],
                'canceled_at' => Time::canonical($p['canceled_at'] ?? null),
                'pending_price_ref' => $pending['price_ref'] ?? null,
                'pending_effective_at' => Time::canonical($pending['effective_at'] ?? null),
                'pending_plan_code' => $pendingPlan?->code,
                'failing_since' => $failing,
                'past_due_since' => $pastDueSince,
                'grace_until' => $graceUntil,
                // A closed grace window lets the next one ask the provider to cancel again.
                'cancel_requested_at' => $pastDueSince === null ? null : $row->cancel_requested_at,
                // A recovery while the grace-end cancel is claimed: the claim no longer stands.
                'grace_cancel_status' => $status === SubscriptionContract::ACTIVE && $row->grace_cancel_status === 'claimed'
                    ? 'superseded' : $row->grace_cancel_status,
                'kernel_revision' => $revision,
                'observed_at' => (string) $p['observed_at'],
                // The price names no plan, or two: no level until config or the mapping says which.
                'attention' => $plan === null ? 'unknown_price' : null,
                'reconciled_at' => null,
            ]);

            $receipt = ['applied' => $revision];

            if ($linking) {
                $this->checkouts->release((int) $row->id);

                foreach ($this->periods->waiting($connectionId, $ref) as $period) {
                    [$row, $settled] = $this->periods->settle($period, $row);
                    $receipt['periods'][] = $settled;
                }
            }

            $row = $this->rederive($row);
            $this->members->sync($member, (string) $p['observed_at'], $row, $event->event_id);

            return $receipt + ['status' => $row->status];
        }, 3);
        $this->afterCommit((int) $row->id);

        return $receipt;
    }

    /** @return array<string, mixed> receipt */
    public function invoicePaid(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $connectionId = (string) $event->connection_id;
        $ref = (string) $p['subscription_id'];
        $found = $this->linkable($this->store->resolve($connectionId, $ref, $p['local_ref'] ?? null), $connectionId, $ref, (string) $p['environment']);
        $row = is_object($found) ? $found : null;

        $receipt = DB::transaction(function () use ($event, $p, $ref, $row) {
            $member = $row === null ? null : $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $row === null ? null : $this->store->lock((int) $row->id);
            [$period, $created] = $this->periods->record($event);

            if (in_array($period->status, PeriodSettler::SETTLED, true)) {
                return ['duplicate' => true, 'period' => $period->status];
            }

            if ($row === null || $member === null) {
                return ['period' => PeriodSettler::UNLINKED, 'created' => $created];
            }

            if ($row->subscription_ref === null) {
                $row = $this->store->update($row, ['subscription_ref' => $ref]);
                $this->checkouts->release((int) $row->id);
            }

            $row = $this->applyHeldFailures($row, (string) $event->connection_id, $ref);
            [$row, $receipt] = $this->periods->settle($period, $row);
            $row = $this->rederive($row);
            $this->members->sync($member, (string) $p['paid_at'], $row, $event->event_id);

            return $receipt + ['status' => $row->status];
        }, 3);

        if ($row !== null) {
            $this->afterCommit((int) $row->id);
        }

        return $receipt;
    }

    /** @return array<string, mixed> receipt */
    public function invoiceFailed(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $connectionId = (string) $event->connection_id;
        $ref = (string) $p['subscription_id'];
        $found = $this->linkable($this->store->resolve($connectionId, $ref, $p['local_ref'] ?? null), $connectionId, $ref, (string) $p['environment']);

        if (!is_object($found)) {
            if ($found !== 'unlinked') {
                return ['skipped' => $found];
            }

            // Held, never dropped: the grace window must still open at this attempt once the subscription is linked.
            $now = Carbon::now();
            DB::table(self::FAILURES)->insertOrIgnore(['connection_id' => $connectionId, 'subscription_ref' => $ref, 'invoice_ref' => (string) $p['invoice_id'],
                'failed_at' => (string) $p['failed_at'], 'event_id' => $event->event_id, 'created_at' => $now, 'updated_at' => $now]);

            return ['held' => true];
        }

        return DB::transaction(function () use ($event, $p, $found) {
            $member = $this->members->lock((string) $found->environment, (string) $found->local_user_id);
            $row = $this->store->lock((int) $found->id);
            $failedAt = (string) $p['failed_at'];

            // A failure of an invoice paid since, or older than the last payment, starts no grace window.
            if ($row->last_paid_at !== null && strcmp($failedAt, (string) $row->last_paid_at) <= 0) {
                return ['skipped' => 'paid_since'];
            }

            $row = $this->rederive($this->failed($row, $failedAt));
            $this->members->sync($member, $failedAt, $row, $event->event_id);

            return ['failing_since' => $row->failing_since, 'status' => $row->status];
        }, 3);
    }

    /** Applies the failed attempt at $failedAt to a locked row: the earliest failure opens the grace window. */
    private function failed(object $row, string $failedAt): object
    {
        if ($row->last_paid_at !== null && strcmp($failedAt, (string) $row->last_paid_at) <= 0) {
            return $row;
        }

        $failing = Time::earliest($row->failing_since, $failedAt);
        $changes = ['failing_since' => $failing];

        if ($row->provider_status === SubscriptionContract::PAST_DUE && $row->past_due_since !== null) {
            $since = Time::earliest($row->past_due_since, $failing);
            $changes += ['past_due_since' => $since, 'grace_until' => Time::addDays($since, $this->settings->graceDays)];
        }

        return $this->store->update($row, $changes);
    }

    /** Applies and removes the failures held for a provider subscription before it was linked to the locked row. */
    private function applyHeldFailures(object $row, string $connectionId, string $subscriptionRef): object
    {
        $held = DB::table(self::FAILURES)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)
            ->orderBy('failed_at')->lockForUpdate()->get();

        foreach ($held as $failure) {
            $row = $this->failed($row, (string) $failure->failed_at);
        }

        if ($held->isNotEmpty()) {
            DB::table(self::FAILURES)->whereIn('id', $held->pluck('id')->all())->delete();
        }

        return $row;
    }

    /**
     * Re-derives a subscription whose deadline may have passed, e.g. from the tick.
     *
     * @return object|null the row as written when its status changed
     */
    public function expire(int $id): ?object
    {
        $row = $this->store->find($id);

        if ($row === null) {
            return null;
        }

        return DB::transaction(function () use ($row) {
            $member = $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $this->store->lock((int) $row->id);
            $deadline = $row->deadline_at;

            if ($deadline === null || strcmp($this->clock->now(), (string) $deadline) < 0) {
                return null;
            }

            $before = $row->status;
            $row = $this->rederive($row);

            if ($row->status === $before) {
                return null;
            }

            $this->members->sync($member, (string) $deadline, $row, 'deadline:' . $row->uuid);

            return $row;
        }, 3);
    }

    /**
     * Claims the grace-end cancel of a subscription under its locks, when it still waits for one: ended while the
     * provider still retries, the grace window run out, nothing asked yet, and no live claim. The claim is written
     * before the locks are released, so a recovery applied during the provider call marks it superseded. Null when
     * there is nothing to claim, e.g. a recovery was applied since the tick selected the row.
     */
    public function claimGraceCancel(int $id): ?object
    {
        $row = $this->store->find($id);

        if ($row === null) {
            return null;
        }

        return DB::transaction(function () use ($row) {
            $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $this->store->lock((int) $row->id);
            $now = $this->clock->now();
            $live = $row->grace_cancel_claim !== null && $row->grace_cancel_claimed_at !== null
                && strcmp($now, Time::addMinutes((string) $row->grace_cancel_claimed_at, self::GRACE_CLAIM_MINUTES)) < 0;

            if (!$this->awaitsGraceCancel($row) || $live) {
                return null;
            }

            return $this->store->update($row, ['grace_cancel_claim' => (string) Str::uuid(), 'grace_cancel_claimed_at' => $now,
                'grace_cancel_status' => 'claimed']);
        }, 3);
    }

    /** Drops a claim when nothing was sent (the provider no longer bills past due, or the call failed). */
    public function releaseGraceCancel(object $claimed): void
    {
        DB::transaction(function () use ($claimed) {
            $this->members->lock((string) $claimed->environment, (string) $claimed->local_user_id);
            $row = $this->store->lock((int) $claimed->id);

            if ($row->grace_cancel_claim === $claimed->grace_cancel_claim) {
                $row = $this->store->update($row, ['grace_cancel_claim' => null, 'grace_cancel_claimed_at' => null,
                    'grace_cancel_status' => $row->grace_cancel_status === 'claimed' ? null : $row->grace_cancel_status]);
                $this->periods->grantPending($row);
            }
        }, 3);
    }

    /**
     * Records the provider's answer to the grace-end cancel of a claim: `requested` (or `rejected`) while the row
     * still waits for it in the same grace window; `superseded` when a recovery was applied meanwhile, in which case
     * a cancel the provider took leaves the recovery's money refund_due and access ended; `stale` otherwise.
     */
    public function graceCancelAnswered(object $claimed, bool $rejected): string
    {
        $result = DB::transaction(function () use ($claimed, $rejected) {
            $member = $this->members->lock((string) $claimed->environment, (string) $claimed->local_user_id);
            $row = $this->store->lock((int) $claimed->id);
            $window = (string) $claimed->grace_until;
            $now = $this->clock->now();
            $clear = ['grace_cancel_claim' => null, 'grace_cancel_claimed_at' => null];

            if ($row->grace_cancel_claim !== $claimed->grace_cancel_claim) {
                return 'stale';
            }

            if ($row->grace_cancel_status === 'superseded') {
                if ($rejected) {
                    $this->periods->grantPending($this->store->update($row, $clear));

                    return 'superseded';
                }

                // The provider canceled after the subscription recovered: it stays ended, the money is due back.
                $this->periods->flagRefunds((int) $row->id, $window, 'recovered_after_grace_cancel');
                $row = $this->rederive($this->store->update($row, $clear + ['grace_cancel_status' => 'requested', 'grace_cancel_window' => $window,
                    'cancel_requested_at' => $now]));
                $this->members->sync($member, $now, $row, 'grace-cancel:' . $row->uuid . ':' . $window);

                return 'superseded';
            }

            if (!$this->awaitsGraceCancel($row) || $row->grace_until !== $claimed->grace_until || $row->subscription_ref !== $claimed->subscription_ref) {
                $this->periods->grantPending($this->store->update($row, $clear + ['grace_cancel_status' => null]));

                return 'stale';
            }

            $row = $this->store->update($row, $clear + ['cancel_requested_at' => $now, 'grace_cancel_status' => $rejected ? 'rejected' : 'requested',
                'grace_cancel_window' => $window, 'attention' => $rejected ? 'cancel_rejected' : $row->attention]);
            $this->periods->grantPending($row);

            return $rejected ? 'rejected' : 'requested';
        }, 3);
        $this->periods->alertRefunds();

        return $result;
    }

    /**
     * Ended while the provider still retries, the grace window run out, nothing asked yet, and no payment accepted
     * since the subscription went past due: such a payment is a recovery the provider has not reported yet, and a
     * cancel now would keep its money and its allowance without access.
     */
    private function awaitsGraceCancel(object $row): bool
    {
        return $row->status === Status::ENDED && $row->provider_status === SubscriptionContract::PAST_DUE && $row->cancel_requested_at === null
            && $row->subscription_ref !== null && $row->grace_until !== null && strcmp($this->clock->now(), (string) $row->grace_until) >= 0
            && !$this->periods->paidSince((int) $row->id, (string) ($row->past_due_since ?? $row->grace_until));
    }

    /** Settles periods that waited for their subscription, once it is linked; e.g. from the tick. */
    public function settleWaiting(string $connectionId, string $subscriptionRef): int
    {
        $row = $this->store->findByRef($connectionId, $subscriptionRef);

        if ($row === null) {
            return 0;
        }

        $count = DB::transaction(function () use ($row, $connectionId, $subscriptionRef) {
            $member = $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $this->store->lock((int) $row->id);
            $count = 0;
            $paidAt = null;

            foreach ($this->periods->waiting($connectionId, $subscriptionRef) as $period) {
                [$row] = $this->periods->settle($period, $row);
                $paidAt = max((string) $paidAt, (string) $period->paid_at);
                $count++;
            }

            if ($count > 0) {
                $row = $this->rederive($row);
                $this->members->sync($member, (string) $paidAt, $row, 'settle:' . $row->uuid);
            }

            return $count;
        }, 3);
        $this->afterCommit((int) $row->id);

        return $count;
    }

    /**
     * The grace window after a provider state: [past_due_since, grace_until, failing_since]. It opens at the first
     * failed attempt (else when past due was observed), survives the provider ending the subscription, and closes
     * when the provider reports it active again.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function grace(object $row, string $status, string $observedAt): array
    {
        $failing = $row->failing_since;

        return match ($status) {
            SubscriptionContract::ACTIVE => [null, null, null],
            SubscriptionContract::PAST_DUE => (function () use ($row, $observedAt, $failing) {
                $since = Time::earliest($row->provider_status === SubscriptionContract::PAST_DUE && $row->past_due_since !== null
                    ? $row->past_due_since : $observedAt, $failing);

                return [$since, Time::addDays($since, $this->settings->graceDays), $failing];
            })(),
            SubscriptionContract::CANCELED => $row->past_due_since !== null ? [$row->past_due_since, $row->grace_until, $failing] : [null, null, $failing],
            default => [null, null, $failing],
        };
    }

    /** After a state transaction committed: hand out due consent confirmations and refund alerts. */
    private function afterCommit(int $subscriptionId): void
    {
        $this->consents->announce($subscriptionId);
        $this->periods->alertRefunds();
    }

    private function rederive(object $row): object
    {
        [$paid, $covered, $refused, $paidPlan] = $this->periods->coverage($row);
        // A renewal not seen yet may still be paid: wait for it; one that arrived and was not accepted pays for nothing.
        $through = $covered === null || $refused ? $covered : Time::addMinutes($covered, $this->settings->renewalWaitHours * 60);
        $derived = StateMachine::derive(SubscriptionStore::facts($row, $paid, $through), $this->clock->now());
        $endedAt = $derived->status === Status::ENDED ? ($row->status === Status::ENDED && $row->ended_at !== null ? $row->ended_at : $derived->endedAt) : null;

        return $this->store->update($row, ['status' => $derived->status, 'deadline_at' => $derived->deadline, 'ended_at' => $endedAt,
            'granted_plan_code' => $this->granted($row->plan_code, $paidPlan), 'covered_until' => $covered]);
    }

    /**
     * The plan whose level the subscription gives: the provider's current plan, but with upgrade.grant_on = paid
     * never above the plan of the latest accepted period, so an upgrade counts once its invoice is settled and a
     * downgrade at once. None when either plan is unknown.
     */
    private function granted(?string $current, ?string $paid): ?string
    {
        $now = $this->plans->get($current);

        if ($now === null || $this->settings->grantOn === 'immediate') {
            return $now?->code;
        }

        $settled = $this->plans->get($paid);

        if ($settled === null) {
            return null;
        }

        return $this->plans->rank($settled->level) < $this->plans->rank($now->level) ? $settled->code : $now->code;
    }

    /** The row, or why a kernel event cannot be applied to it. */
    private function linkable(?object $row, string $connectionId, string $ref, string $environment): object|string
    {
        return match (true) {
            $row === null => 'unlinked',
            $row->connection_id !== $connectionId || $row->environment !== $environment => 'other_connection',
            $row->subscription_ref !== null && $row->subscription_ref !== $ref => 'local_ref_conflict',
            default => $row,
        };
    }
}

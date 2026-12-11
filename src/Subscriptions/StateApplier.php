<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\State\StateMachine;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Support\Facades\DB;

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
        private History $history,
        private Mails $mails,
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

        try {
            $receipt = DB::transaction(fn () => $this->applyChanged($event, $p, $connectionId, $ref, $row), 3);
        } catch (ErasedMeanwhile) {
            return ['skipped' => 'erased'];
        }

        $this->afterCommit((int) $row->id);

        return $receipt;
    }

    /** @return array<string, mixed> receipt */
    private function applyChanged(IntegrationEvent $event, array $p, string $connectionId, string $ref, object $row): array
    {
        [$member, $row] = $this->lockLinked($row);
        $revision = (int) $p['revision'];

        if ($revision <= (int) $row->kernel_revision) {
            return ['skipped' => 'stale', 'revision' => (int) $row->kernel_revision];
        }

        $status = (string) $p['status'];
        $observedAt = (string) $p['observed_at'];

        // An active state ends the failures observed before it; later ones start the next series.
        if ($status === SubscriptionContract::ACTIVE && $row->failing_since !== null && strcmp((string) $row->failing_since, $observedAt) <= 0) {
            $row = $this->store->update($row, ['failing_since' => null]);
        }

        $row = $this->applyHeldFailures($row, $connectionId, $ref, $status === SubscriptionContract::ACTIVE ? $observedAt : null);
        $environment = (string) $row->environment;
        $plan = $this->prices->planFor((string) $p['price_ref'], $connectionId, $environment);
        $pending = is_array($p['pending_change'] ?? null) ? $p['pending_change'] : null;
        $pendingPlan = $pending === null ? null : $this->prices->planFor((string) $pending['price_ref'], $connectionId, $environment);
        // An upgrade the provider applies only once its prorated invoice is paid (K51b); until then the old price bills.
        $update = is_array($p['pending_update'] ?? null) ? $p['pending_update'] : null;
        $updatePlan = $update === null ? null : $this->prices->planFor((string) $update['price_ref'], $connectionId, $environment);
        [$pastDueSince, $graceUntil, $failing] = $this->grace($row, $status, (string) $p['observed_at']);
        $linking = $row->subscription_ref === null;
        $previousPlan = $row->plan_code;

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
            'pending_update_ref' => $update === null ? null : (string) $update['invoice_id'],
            'pending_update_plan_code' => $updatePlan?->code,
            'failing_since' => $failing,
            'past_due_since' => $pastDueSince,
            'grace_until' => $graceUntil,
            'kernel_revision' => $revision,
            'observed_at' => (string) $p['observed_at'],
            // The price names no plan, or two: no level until config or the mapping says which.
            'attention' => $plan === null ? 'unknown_price' : null,
            'reconciled_at' => null,
        ]);

        $receipt = ['applied' => $revision];
        Refunds::reconcileCancels((int) $row->id, $status, $observedAt);

        if ($previousPlan !== null && $plan !== null && $previousPlan !== $plan->code) {
            $this->history->record((int) $row->id, $observedAt, History::PLAN, (string) $previousPlan, $plan->code);
        }

        if ($linking) {
            $this->checkouts->release((int) $row->id);

            foreach ($this->periods->waiting($connectionId, $ref) as $period) {
                [$row, $settled] = $this->periods->settle($period, $row);
                $receipt['periods'][] = $settled;
            }
        }

        $row = $this->rederive($row, $observedAt);
        $this->members->sync($member, (string) $p['observed_at'], $row, $event->event_id);

        return $receipt + ['status' => $row->status];
    }

    /** @return array<string, mixed> receipt */
    public function invoicePaid(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $connectionId = (string) $event->connection_id;
        $ref = (string) $p['subscription_id'];
        $found = $this->linkable($this->store->resolve($connectionId, $ref, $p['local_ref'] ?? null), $connectionId, $ref, (string) $p['environment']);
        $row = is_object($found) ? $found : null;

        $apply = fn (?object $row): array => DB::transaction(function () use ($event, $p, $ref, $row) {
            [$member, $row] = $row === null ? [null, null] : $this->lockLinked($row);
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

            // Before the first provider state, held failures wait for it: an active state ends those observed before it.
            if ($row->provider_status !== null) {
                $row = $this->applyHeldFailures($row, (string) $event->connection_id, $ref);
            }

            [$row, $receipt] = $this->periods->settle($period, $row);
            $row = $this->rederive($row, (string) $p['paid_at']);
            $this->members->sync($member, (string) $p['paid_at'], $row, $event->event_id);

            return $receipt + ['status' => $row->status];
        }, 3);

        try {
            $receipt = $apply($row);
        } catch (ErasedMeanwhile) {
            // Erased since it was read: the payment is recorded as for any erased subscription, unlinked.
            $row = null;
            $receipt = $apply(null);
        }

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

        try {
            return DB::transaction(fn () => $this->applyFailed($event, $p, $found), 3);
        } catch (ErasedMeanwhile) {
            return ['skipped' => 'erased'];
        }
    }

    /** @return array<string, mixed> receipt */
    private function applyFailed(IntegrationEvent $event, array $p, object $found): array
    {
        [$member, $row] = $this->lockLinked($found);
        $failedAt = (string) $p['failed_at'];

        // An unpaid top-up of an upgrade still deferred leaves the paid plan billing: no grace window, no dunning, only the history.
        // An upgrade applied at once bills the new price, so its failure counts like any other.
        if (($p['billing_reason'] ?? null) === 'update' && $row->pending_update_ref !== null && $row->pending_update_ref === (string) $p['invoice_id']) {
            $this->history->record((int) $row->id, $failedAt, History::FAILED, null, 'update');

            return ['skipped' => 'update_invoice'];
        }

        // A failure of an invoice paid since, or older than the last payment, starts no grace window.
        if ($row->last_paid_at !== null && strcmp($failedAt, (string) $row->last_paid_at) <= 0) {
            return ['skipped' => 'paid_since'];
        }

        $this->history->record((int) $row->id, $failedAt, History::FAILED);
        $row = $this->rederive($this->failed($row, $failedAt), $failedAt);
        $this->members->sync($member, $failedAt, $row, $event->event_id);

        return ['failing_since' => $row->failing_since, 'status' => $row->status];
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

    /**
     * Applies and removes the failures held for a provider subscription before it was linked to the locked row. With
     * $after (an active observation), failures up to it are only removed: that recovery ended them.
     */
    private function applyHeldFailures(object $row, string $connectionId, string $subscriptionRef, ?string $after = null): object
    {
        $held = DB::table(self::FAILURES)->where('connection_id', $connectionId)->where('subscription_ref', $subscriptionRef)
            ->orderBy('failed_at')->lockForUpdate()->get();

        foreach ($held as $failure) {
            if ($after === null || strcmp((string) $failure->failed_at, $after) > 0) {
                $row = $this->failed($row, (string) $failure->failed_at);
            }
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

        if ($row === null || $row->erased_at !== null) {
            return null;
        }

        try {
            return DB::transaction(fn () => $this->applyDeadline($row), 3);
        } catch (ErasedMeanwhile) {
            return null;
        }
    }

    private function applyDeadline(object $row): ?object
    {
        [$member, $row] = $this->lockLinked($row);
        $deadline = $row->deadline_at;

        if ($deadline === null || strcmp($this->clock->now(), (string) $deadline) < 0) {
            return null;
        }

        $before = $row->status;
        $row = $this->rederive($row, (string) $deadline);

        if ($row->status === $before) {
            return null;
        }

        $this->members->sync($member, (string) $deadline, $row, 'deadline:' . $row->uuid);

        return $row;
    }

    /**
     * Ends access at once after a refund or a withdrawal: the subscription is ended from $at on, whatever the provider
     * reports later, and the member's level is recomputed. A second call keeps the first time and reason.
     *
     * @param string $reason refunded or withdrawn
     * @return object the row as written
     */
    public function revoke(int $id, string $at, string $reason, string $actorId): object
    {
        $row = $this->store->find($id) ?? throw new ConcurrentChange("Subscription {$id} is gone.");

        return DB::transaction(function () use ($row, $at, $reason, $actorId) {
            $member = $this->members->lock((string) $row->environment, (string) $row->local_user_id);
            $row = $this->store->lock((int) $row->id);

            if ($row->revoked_at !== null) {
                return $row;
            }

            $row = $this->store->update($row, ['revoked_at' => $at, 'revoke_reason' => $reason]);
            $this->history->record((int) $row->id, $at, History::REVOKED, null, $reason, $actorId);
            $row = $this->rederive($row, $at);
            $this->members->sync($member, $at, $row, 'revoke:' . $row->uuid);

            return $row;
        }, 3);
    }

    /** Settles periods that waited for their subscription, once it is linked; e.g. from the tick. */
    public function settleWaiting(string $connectionId, string $subscriptionRef): int
    {
        $row = $this->store->findByRef($connectionId, $subscriptionRef);

        if ($row === null || $row->erased_at !== null) {
            return 0;
        }

        $settle = function () use ($row, $connectionId, $subscriptionRef) {
            [$member, $row] = $this->lockLinked($row);
            $count = 0;
            $paidAt = null;

            foreach ($this->periods->waiting($connectionId, $subscriptionRef) as $period) {
                [$row] = $this->periods->settle($period, $row);
                $paidAt = max((string) $paidAt, (string) $period->paid_at);
                $count++;
            }

            if ($count > 0) {
                $row = $this->rederive($row, (string) $paidAt);
                $this->members->sync($member, (string) $paidAt, $row, 'settle:' . $row->uuid);
            }

            return $count;
        };

        try {
            $count = DB::transaction($settle, 3);
        } catch (ErasedMeanwhile) {
            return 0;
        }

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
            // Failures observed after this active state (kept by changed()) open the next grace window.
            SubscriptionContract::ACTIVE => [null, null, $failing !== null && strcmp((string) $failing, $observedAt) > 0 ? $failing : null],
            SubscriptionContract::PAST_DUE => (function () use ($row, $observedAt, $failing) {
                $since = Time::earliest($row->provider_status === SubscriptionContract::PAST_DUE && $row->past_due_since !== null
                    ? $row->past_due_since : $observedAt, $failing);

                return [$since, Time::addDays($since, $this->settings->graceDays), $failing];
            })(),
            SubscriptionContract::CANCELED => $row->past_due_since !== null ? [$row->past_due_since, $row->grace_until, $failing] : [null, null, $failing],
            default => [null, null, $failing],
        };
    }

    /** After a state transaction committed: hand out due consent confirmations. */
    private function afterCommit(int $subscriptionId): void
    {
        $this->consents->announce($subscriptionId);
    }

    /** @param string|null $at the provider time of the fact that changed it, for the history; default: now */
    private function rederive(object $row, ?string $at = null): object
    {
        [$paid, $covered, $refused, $paidPlan] = $this->periods->coverage($row);
        // A renewal not seen yet may still be paid: wait for it; one that arrived and was not accepted pays for nothing.
        $through = $covered === null || $refused ? $covered : Time::addMinutes($covered, $this->settings->renewalWaitHours * 60);
        $derived = StateMachine::derive(SubscriptionStore::facts($row, $paid, $through), $this->clock->now());
        $endedAt = $derived->status === Status::ENDED ? ($row->status === Status::ENDED && $row->ended_at !== null ? $row->ended_at : $derived->endedAt) : null;

        $next = $this->store->update($row, ['status' => $derived->status, 'deadline_at' => $derived->deadline, 'ended_at' => $endedAt,
            'granted_plan_code' => $this->granted($row->plan_code, $paidPlan), 'covered_until' => $covered]);

        if ($next->status !== $row->status) {
            $entry = $this->history->record((int) $row->id, $at ?? $this->clock->now(), History::STATUS, (string) $row->status, (string) $next->status);

            // The provider confirmed a cancel at the period end: confirm it to the member once, in this transaction.
            if ($next->status === Status::CANCELED) {
                $this->mails->queue((int) $row->id, Mails::CANCEL, 'h' . $entry);
            }
        }

        return $next;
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

    /**
     * Locks the member, then the subscription read before the transaction. An erasure that committed in between
     * unlinked the user read: the transaction rolls back, with the member row lock() may have recreated.
     *
     * @return array{0: object, 1: object} the member and the locked row
     * @throws ErasedMeanwhile
     */
    private function lockLinked(object $row): array
    {
        $member = $this->members->lock((string) $row->environment, (string) $row->local_user_id);
        $locked = $this->store->lock((int) $row->id);

        return $locked->erased_at === null ? [$member, $locked] : throw new ErasedMeanwhile();
    }

    /** The row, or why a kernel event cannot be applied to it. */
    private function linkable(?object $row, string $connectionId, string $ref, string $environment): object|string
    {
        return match (true) {
            $row === null => 'unlinked',
            // Erased for a data subject: a replay or a late event never links the user again (a paid invoice stays unlinked).
            $row->erased_at !== null => 'erased',
            $row->connection_id !== $connectionId || $row->environment !== $environment => 'other_connection',
            $row->subscription_ref !== null && $row->subscription_ref !== $ref => 'local_ref_conflict',
            default => $row,
        };
    }
}

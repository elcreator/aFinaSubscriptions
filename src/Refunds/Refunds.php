<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Refunds\PaymentRefunder;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Security\Gate;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money back for a subscription, always through the kernel's PaymentRefunder, never twice:
 *
 * - endNow(): refunds the last accepted period and ends access at once. Earlier periods are not touched.
 * - withdraw(): the consumer withdrew in the service-mode window; refunds what WithdrawalWindow::proRata() leaves
 *   after the part provided (LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5, LB-CJEU-C-641-19) and ends access at once.
 *
 * One package refund per period (afsub_refunds). Its amount and kernel key are committed before the kernel is asked,
 * so a crash or a second click asks again with the same key and amount and the kernel answers with the same refund.
 * The amount is what is due (the whole period, or the withdrawal's pro-rata rest) less refunds of the payment already
 * recorded by aFina (one made in the provider's dashboard included); when nothing is left nothing is sent (`covered`). Only a refusal before the kernel
 * reserved anything (RefundRefusedException) or a failed refund lets a later attempt recompute the amount; a failed
 * one gets a new key.
 *
 * Access ends once the kernel holds the refund (requested, pending, unknown or confirmed). The provider is then asked
 * to cancel now: an explicit manager action, never the package's own decision.
 */
final class Refunds
{
    public const TABLE = 'afsub_refunds';

    public const END_NOW = 'end_now';
    public const WITHDRAWAL = 'withdrawal';

    /** Written, the kernel not asked yet or its answer lost. */
    public const INTENT = 'intent';
    /** Refused by the kernel before anything was reserved. */
    public const REFUSED = 'refused';
    /** Nothing left to return: earlier refunds of the payment took it. */
    public const COVERED = 'covered';

    /** Kernel refund statuses that do not change any more. */
    public const SETTLED = [RefundStatus::CONFIRMED, RefundStatus::FAILED];

    /** Provider cancel answers that need no further call. */
    public const CANCEL_DONE = ['confirmed', 'pending', 'not_needed'];

    /** How far a declared withdrawal time may lie ahead of the clock. */
    public const SKEW_MINUTES = 5;

    /**
     * @param \Closure(): PaymentRefunder $refunder
     * @param \Closure(): RefundQueries $queries
     * @param \Closure(): RecurringPayments $recurring
     * @param \Closure(): ConnectionRepository $connections
     */
    public function __construct(
        private SubscriptionStore $store,
        private StateApplier $applier,
        private WithdrawalWindow $window,
        private Gate $gate,
        private Clock $clock,
        private \Closure $refunder,
        private \Closure $queries,
        private \Closure $recurring,
        private \Closure $connections,
    ) {
    }

    /**
     * Refunds the last accepted period with a charge and ends access now.
     *
     * @param string $channel manager or mcp, for the actor
     * @throws SubscriptionRefused
     * @throws \Elcreator\aFinaSubscriptions\Security\Forbidden
     */
    public function endNow(string $subscriptionId, string $reason, string $channel = 'manager'): RefundReceipt
    {
        $this->gate->requireRefund();
        $reason = self::reason($reason);
        $row = $this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found');
        $period = DB::table(PeriodSettler::TABLE)->where('subscription_id', $row->id)->where('status', PeriodSettler::ALLOCATED)
            ->where('amount_minor', '>', 0)->orderByRaw('coalesce(period_start, paid_at) desc')->orderByDesc('id')->first()
            ?? throw new SubscriptionRefused('nothing_to_refund');

        return $this->run($row, $period, self::END_NOW, (int) $period->amount_minor, $reason, $this->gate->actorId($channel), null);
    }

    /**
     * Carries out a withdrawal declared at $withdrawnAt in the service-mode window: the pro-rata refund of the first
     * period, then access ends now.
     *
     * @throws SubscriptionRefused
     * @throws \Elcreator\aFinaSubscriptions\Security\Forbidden
     */
    public function withdraw(string $subscriptionId, string $withdrawnAt, string $reason, string $channel = 'manager'): RefundReceipt
    {
        $this->gate->requireRefund();
        $reason = self::reason($reason);
        $row = $this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found');

        if (!Time::valid($withdrawnAt) || strcmp($withdrawnAt, Time::addMinutes($this->clock->now(), self::SKEW_MINUTES)) > 0) {
            throw new SubscriptionRefused('invalid_withdrawal_time');
        }

        $state = $this->window->state($subscriptionId, $withdrawnAt);

        if (($state['mode'] ?? null) === 'content') {
            throw new SubscriptionRefused('withdrawal_waived');
        }

        $due = $this->window->proRata($subscriptionId, $withdrawnAt) ?? throw new SubscriptionRefused('withdrawal_closed');
        $period = DB::table(PeriodSettler::TABLE)->where('uuid', $due['period_id'])->first() ?? throw new SubscriptionRefused('nothing_to_refund');

        return $this->run($row, $period, self::WITHDRAWAL, (int) $due['refund_minor'], $reason, $this->gate->actorId($channel), $withdrawnAt);
    }

    /** @return list<object> the package refunds of a subscription, oldest first */
    public function forSubscription(int $subscriptionId): array
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->orderBy('id')->get()->all();
    }

    private function run(object $row, object $period, string $kind, int $wanted, string $reason, string $actor, ?string $withdrawnAt): RefundReceipt
    {
        $refund = $this->intent($row, $period, $kind, $wanted, $reason, $actor, $withdrawnAt);

        // One refund row per period: a refund of the other kind recorded already is neither returned as this one nor topped up.
        if ($refund->kind !== $kind) {
            throw new SubscriptionRefused('refund_already_recorded');
        }

        if (!in_array($refund->status, [self::COVERED, RefundStatus::CONFIRMED, RefundStatus::FAILED], true)) {
            $refund = $this->ask($refund, $period);
        }

        if ($refund->status === RefundStatus::FAILED) {
            throw new SubscriptionRefused('refund_failed', $refund->error_code === null ? null : (string) $refund->error_code);
        }

        // The kernel holds the money (or nothing was left to return): access ends now, then billing.
        $row = $this->applier->revoke((int) $row->id, $this->clock->now(), $refund->kind === self::WITHDRAWAL ? 'withdrawn' : 'refunded', $actor);
        $cancel = $this->cancel($row, $refund, $actor);

        return new RefundReceipt((string) $refund->kind, (string) $row->uuid, (string) $period->uuid, (string) $refund->status, (int) $refund->amount_minor,
            (string) $refund->currency, $refund->refund_id === null ? null : (string) $refund->refund_id, $row->revoked_at !== null, $cancel);
    }

    /** The period's refund row: claimed now, or the one written before; a refused or failed one is renewed. */
    private function intent(object $row, object $period, string $kind, int $wanted, string $reason, string $actor, ?string $withdrawnAt): object
    {
        $existing = DB::table(self::TABLE)->where('period_id', $period->id)->first();

        if ($existing !== null && !in_array($existing->status, [self::REFUSED, RefundStatus::FAILED], true)) {
            return $existing;
        }

        $amount = max(0, min($wanted, (int) $period->amount_minor) - $this->held($period));
        $attempt = $existing === null ? 1 : (int) $existing->attempt + ($existing->status === RefundStatus::FAILED ? 1 : 0);
        $values = [
            'kind' => $kind,
            'amount_minor' => $amount,
            'attempt' => $attempt,
            'idempotency_key' => 'afsub:refund:' . $period->uuid . ':' . $attempt,
            'reason' => $reason,
            'actor_id' => substr($actor, 0, 64),
            'withdrawn_at' => $withdrawnAt,
            'status' => $amount > 0 ? self::INTENT : self::COVERED,
            'refund_id' => null,
            'error_code' => null,
            'updated_at' => Carbon::now(),
        ];

        if ($existing === null) {
            DB::table(self::TABLE)->insertOrIgnore($values + [
                'uuid' => (string) Str::uuid(),
                'subscription_id' => $row->id,
                'period_id' => $period->id,
                'payment_id' => (string) $period->payment_id,
                'currency' => (string) $period->currency,
                'created_at' => Carbon::now(),
            ]);
        } else {
            // Only the row as read: a concurrent attempt that renewed it first wins.
            DB::table(self::TABLE)->where('id', $existing->id)->where('status', $existing->status)->where('attempt', $existing->attempt)->update($values);
        }

        return DB::table(self::TABLE)->where('period_id', $period->id)->first();
    }

    /** Asks the kernel with the row's key and amount, outside any transaction, and records its answer. */
    private function ask(object $refund, object $period): object
    {
        try {
            $outcome = ($this->refunder)()->refund(new RefundInstruction((string) $refund->payment_id, new Money((int) $refund->amount_minor, (string) $refund->currency),
                (string) $refund->idempotency_key, (string) $refund->actor_id, (string) $refund->reason, null, (string) $period->environment));
        } catch (RefundRefusedException $e) {
            DB::table(self::TABLE)->where('id', $refund->id)->where('idempotency_key', $refund->idempotency_key)->whereNotIn('status', self::SETTLED)
                ->update(['status' => self::REFUSED, 'error_code' => substr($e->reason, 0, 64), 'updated_at' => Carbon::now()]);

            throw new SubscriptionRefused('refund_refused', $e->reason);
        }

        // Only the attempt this answer belongs to, and never back from a settled status: a slow answer is older news.
        DB::table(self::TABLE)->where('id', $refund->id)->where('idempotency_key', $refund->idempotency_key)
            ->when(!in_array($outcome->status, self::SETTLED, true), static fn ($q) => $q->whereNotIn('status', self::SETTLED))
            ->update(['status' => $outcome->status, 'refund_id' => $outcome->refundId,
                'error_code' => $outcome->errorCode === null ? null : substr($outcome->errorCode, 0, 64), 'updated_at' => Carbon::now()]);
        $row = DB::table(self::TABLE)->where('id', $refund->id)->first();

        // A newer attempt took the row meanwhile: its own call reports it; this one must not end access on its behalf.
        if ($row->idempotency_key !== $refund->idempotency_key || in_array($row->status, [self::INTENT, self::REFUSED], true)) {
            throw new SubscriptionRefused('refund_superseded');
        }

        return $row;
    }

    /** What was refunded of the period's payment already: refunds that did not fail, aFina's and the provider's own. */
    private function held(object $period): int
    {
        $held = 0;

        foreach (($this->queries)()->forPayment((string) $period->payment_id) as $refund) {
            if ($refund->status !== RefundStatus::FAILED) {
                $held += $refund->amountMinor;
            }
        }

        return $held;
    }

    /**
     * Asks the provider to stop billing now; access has already ended here. A confirmed or pending cancel is not asked
     * again; an unknown one is asked again with the same key (the kernel never sends it twice), a rejected or failed
     * one with a new key.
     */
    private function cancel(object $row, object $refund, string $actor): string
    {
        if (in_array($refund->provider_cancel, self::CANCEL_DONE, true)) {
            return (string) $refund->provider_cancel;
        }

        // An unknown status (invoice paid before any state event) still bills until told otherwise: only canceled skips.
        if ($row->subscription_ref === null || $row->provider_status === SubscriptionContract::CANCELED) {
            return $this->cancelled($refund, 'not_needed', (int) $refund->cancel_attempt);
        }

        $attempt = max(1, (int) $refund->cancel_attempt + (in_array($refund->provider_cancel, ['rejected', 'error'], true) ? 1 : 0));

        try {
            $connection = ($this->connections)()->get((string) $row->connection_id);
            $context = new ExecutionContext((string) $row->environment, $connection->id(), $connection->accountKey(), IntegrationEvent::newId(), substr($actor, 0, 64));
            $answer = ($this->recurring)()->cancel($context, (string) $row->subscription_ref, false, 'afsub:refund_cancel:' . $refund->uuid . ':' . $attempt);
        } catch (\Throwable) {
            return $this->cancelled($refund, 'error', $attempt);
        }

        return $this->cancelled($refund, match ($answer->status) {
            OutcomeStatus::CONFIRMED => 'confirmed',
            OutcomeStatus::PENDING => 'pending',
            OutcomeStatus::REJECTED => 'rejected',
            default => 'unknown',
        }, $attempt);
    }

    private function cancelled(object $refund, string $answer, int $attempt): string
    {
        DB::table(self::TABLE)->where('id', $refund->id)->update(['provider_cancel' => $answer, 'cancel_attempt' => $attempt, 'updated_at' => Carbon::now()]);

        return $answer;
    }

    /**
     * The status of a package refund as the kernel sees it now: a refund still open here may have settled since the
     * click that asked for it.
     */
    public function current(object $refund): string
    {
        if ($refund->refund_id === null || !in_array($refund->status, [RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN], true)) {
            return (string) $refund->status;
        }

        foreach (($this->queries)()->forPayment((string) $refund->payment_id) as $record) {
            if ($record->uuid === $refund->refund_id) {
                return $record->status;
            }
        }

        return (string) $refund->status;
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new SubscriptionRefused('reason_required');
        }

        return mb_substr($reason, 0, 255);
    }
}

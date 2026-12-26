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
use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFina\Payments\RefundRequestException;
use Elcreator\aFina\Finance\Refunds\RefundInstruction;
use Elcreator\aFina\Finance\Refunds\RefundQueries;
use Elcreator\aFina\Finance\Refunds\RefundRefusedException;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Security\Gate;
use Elcreator\aFinaSubscriptions\Subscriptions\ErasedMeanwhile;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Ticker;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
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
 * A refund the kernel reports failed after it ended access, and a cancel that did not go through, are asked again by
 * retry() for that period only. A cancel never asked because the process stopped after access ended, or claimed but
 * stopped before its answer, is asked by the tick (resumeCancels()).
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

    /** Provider cancels that ended billing. */
    public const CANCEL_DONE = ['confirmed', 'not_needed'];
    /** Provider cancels asked and not answered for sure yet: settled by a later subscription state or a lookup. */
    public const CANCEL_OPEN = ['requested', 'pending'];
    /** Provider cancels that did not go through, or may not have: the member may still be billed. */
    public const CANCEL_FAILED = ['rejected', 'error', 'unknown', 'failed'];
    /** Refund statuses after which run() ends access: the kernel holds the refund, or nothing was left to return. */
    public const HELD = [RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN, RefundStatus::CONFIRMED, self::COVERED];

    /** A sibling refund row's cancel in one of these covers the subscription: no second cancel goes out (unknown may have). */
    private const CANCEL_COVERS = ['confirmed', 'requested', 'pending', 'unknown'];

    /** After how long a claimed cancel without an answer counts as interrupted: well past the kernel's operation lease. */
    public const CANCEL_STALE_MINUTES = 15;

    /** How far a declared withdrawal time may lie ahead of the clock. */
    public const SKEW_MINUTES = 5;

    /** Refunds whose kernel record could not be read in the last settleFailures() scan. */
    private int $lookupFailures = 0;

    private int $resumeFailures = 0;

    /**
     * @param \Closure(): PaymentRefunder $refunder
     * @param \Closure(): RefundQueries $queries
     * @param \Closure(): RecurringPayments $recurring
     * @param \Closure(): ConnectionRepository $connections
     * @param (\Closure(): RefundRequests)|null $requests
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
        private ?\Closure $requests = null,
        private ?Consents $consents = null,
        private ?History $history = null,
    ) {
    }

    /**
     * The member's own withdrawal in the service-mode window (LB-SK-CONSUMER-20A), declared now on the site: becomes an
     * aFina refund request (K51d, `withdrawal`) of the pro-rata rest of the first period, which a manager decides. Nothing
     * is refunded and access stays until then; an approval ends access (approvedWithdrawal()). A repeat returns the same
     * request. When nothing is left to refund (earlier refunds cover the pro-rata rest) the kernel takes no request:
     * the withdrawal is recorded in the member's history (`recorded`, no request id) and a manager carries it out with
     * withdraw() at its time, which ends access and cancels billing without any refund.
     *
     * @return array{request_id: ?string, status: string, amount_minor: int, currency: string, withdrawn_at?: string}
     * @throws SubscriptionRefused
     */
    public function requestWithdrawal(string $subscriptionId, int $userId): array
    {
        $row = $this->store->findByUuid($subscriptionId);

        if ($row === null || (string) $row->local_user_id !== (string) $userId || $this->requests === null) {
            throw new SubscriptionRefused('not_found');
        }

        $key = self::withdrawalKey((string) $row->uuid);
        // A repeat returns the request filed first: its amount, counted from an earlier time, would differ now.
        $filed = ($this->requests)()->findByKey(RefundEvents::SOURCE, $key);

        if ($filed !== null) {
            return ['request_id' => $filed->id, 'status' => $filed->status, 'amount_minor' => $filed->amountMinor, 'currency' => $filed->currency];
        }

        $notice = DB::table(History::TABLE)->where('subscription_id', $row->id)->where('kind', History::WITHDRAWAL)->orderBy('id')->first();

        if ($notice !== null) {
            return $this->recordedWithdrawal($notice);
        }

        $withdrawnAt = $this->clock->now();
        $state = $this->window->state($subscriptionId, $withdrawnAt);

        if (($state['mode'] ?? null) === 'content') {
            throw new SubscriptionRefused('withdrawal_waived');
        }

        if (($state['reason'] ?? null) === 'expired') {
            $this->recordLate((int) $row->id, $withdrawnAt, $userId);
        }

        $due = $this->window->proRata($subscriptionId, $withdrawnAt) ?? throw new SubscriptionRefused('withdrawal_closed');
        $period = DB::table(PeriodSettler::TABLE)->where('uuid', $due['period_id'])->first() ?? throw new SubscriptionRefused('nothing_to_refund');
        $amount = max(0, min((int) $due['refund_minor'], (int) $period->amount_minor) - $this->held($period));

        if ($amount === 0 && $this->history !== null && in_array($period->status, PeriodSettler::ACCEPTED, true)) {
            $id = $this->history->record((int) $row->id, $withdrawnAt, History::WITHDRAWAL, null, (string) $period->uuid, 'member:' . $userId);

            return $this->recordedWithdrawal(DB::table(History::TABLE)->where('id', $id)->first());
        }

        if ($amount === 0 || $period->status !== PeriodSettler::ALLOCATED) {
            throw new SubscriptionRefused('nothing_to_refund');
        }

        $consent = $this->consents?->forSubscription((int) $row->id);
        // References and flags only: the kernel shows note and evidence to managers.
        $evidence = array_filter([
            'withdrawn_at' => $withdrawnAt,
            'subscription' => (string) $row->uuid,
            'period' => (string) $period->uuid,
            'consent_mode' => $consent['mode'] ?? null,
            'consent_text_version' => $consent['text_version'] ?? null,
            'consent_accepted_at' => $consent['accepted_at'] ?? null,
            // The service box asks for access at once; only the content box waives the right (never filed: refused above).
            'immediate_start_requested' => $consent !== null,
            'waiver_acknowledged' => ($consent['mode'] ?? null) === 'content',
            'pro_rata_charge_minor' => (int) $due['charge_minor'],
        ], static fn ($v) => $v !== null);

        try {
            $request = ($this->requests)()->create((string) $period->payment_id, $amount, 'withdrawal', 'customer', RefundEvents::SOURCE,
                $key, 'Withdrawal of subscription ' . $row->uuid . ' (aFinaSubscriptions)', $evidence);
        } catch (RefundRequestException $e) {
            throw new SubscriptionRefused('refund_request_refused', $e->reason);
        }

        return ['request_id' => $request->id, 'status' => $request->status, 'amount_minor' => $request->amountMinor, 'currency' => $request->currency];
    }

    /** The kernel's key of the member's withdrawal request. */
    public static function withdrawalKey(string $subscriptionUuid): string
    {
        return 'withdrawal:' . $subscriptionUuid;
    }

    /** Kept so that a refusal a later holiday list would not have made can be found (WithdrawalReview). */
    private function recordLate(int $subscriptionId, string $at, int $userId): void
    {
        if ($this->history !== null && !DB::table(History::TABLE)->where('subscription_id', $subscriptionId)->where('kind', History::WITHDRAWAL_LATE)->exists()) {
            $this->history->record($subscriptionId, $at, History::WITHDRAWAL_LATE, null, null, 'member:' . $userId);
        }
    }

    /** @return array{request_id: null, status: string, amount_minor: int, currency: string, withdrawn_at: string} */
    private function recordedWithdrawal(object $notice): array
    {
        $currency = DB::table(PeriodSettler::TABLE)->where('uuid', (string) $notice->to)->value('currency');

        return ['request_id' => null, 'status' => 'recorded', 'amount_minor' => 0, 'currency' => (string) $currency, 'withdrawn_at' => (string) $notice->at];
    }

    /**
     * A manager approved the member's withdrawal request and the kernel sent its refund: access ends now, the refund is
     * recorded as this period's withdrawal (key of the request) and the provider is asked to cancel; the tick asks again
     * if this stops in between. A period with a refund recorded already keeps it and only ends access and asks the cancel.
     *
     * @return string the provider cancel state
     * @throws ErasedMeanwhile the subscription was erased: nothing is written
     */
    public function approvedWithdrawal(object $period, string $requestId, ?string $refundId, string $refundStatus, int $amountMinor, string $decidedBy,
        string $at): string
    {
        $row = $this->store->find((int) $period->subscription_id) ?? throw new SubscriptionRefused('not_found');
        $actor = substr('refund_request:' . $decidedBy, 0, 64);

        // revoke() takes the member and subscription locks and refuses an erased row: the refund row is written under them.
        [$row, $refund] = DB::transaction(function () use ($row, $period, $requestId, $refundId, $refundStatus, $amountMinor, $actor, $at) {
            $row = $this->applier->revoke((int) $row->id, $at, 'withdrawn', $actor);
            $this->recordRequestRefund($row, $period, $requestId, $refundId, $refundStatus, $amountMinor, $actor);

            return [$row, DB::table(self::TABLE)->where('period_id', $period->id)->first()];
        }, 3);

        // The period's earlier refund stays as it is (no money moves here), but billing must stop now that access ended.
        if ($refund->idempotency_key !== RefundEvents::REQUEST_KEY . $requestId) {
            return $this->cancel($row, $refund, $actor);
        }

        DB::table(self::TABLE)->where('id', $refund->id)->whereNull('ended_access_at')->update(['ended_access_at' => (string) $row->revoked_at]);

        return $this->cancel($row, DB::table(self::TABLE)->where('id', $refund->id)->first(), $actor);
    }

    private function recordRequestRefund(object $row, object $period, string $requestId, ?string $refundId, string $refundStatus, int $amountMinor,
        string $actor): void
    {
        DB::table(self::TABLE)->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'subscription_id' => $row->id,
            'period_id' => $period->id,
            'kind' => self::WITHDRAWAL,
            'payment_id' => (string) $period->payment_id,
            'due_minor' => $amountMinor,
            'amount_minor' => $amountMinor,
            'currency' => (string) $period->currency,
            'attempt' => 1,
            'idempotency_key' => RefundEvents::REQUEST_KEY . $requestId,
            'reason' => 'Refund request ' . $requestId,
            'actor_id' => $actor,
            'status' => $refundStatus,
            'refund_id' => $refundId,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * Refunds the last accepted period with a charge and ends access now.
     *
     * @param string $channel manager or mcp, for the actor
     * @param array<string, int>|null $revoke credits to take back per allowance kind once the refund is confirmed (a
     *        kind left out takes the proposal); null: the refund waits for a credits decision (Revocations)
     * @throws SubscriptionRefused
     * @throws \Elcreator\aFinaSubscriptions\Security\Forbidden
     */
    public function endNow(string $subscriptionId, string $reason, string $channel = 'manager', ?array $revoke = null): RefundReceipt
    {
        $this->gate->requireRefund();
        $reason = self::reason($reason);
        $row = self::notErased($this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found'));
        $period = DB::table(PeriodSettler::TABLE)->where('subscription_id', $row->id)->where('status', PeriodSettler::ALLOCATED)
            ->where('amount_minor', '>', 0)->orderByRaw('coalesce(period_start, paid_at) desc')->orderByDesc('id')->first()
            ?? throw new SubscriptionRefused('nothing_to_refund');

        return $this->run($row, $period, self::END_NOW, (int) $period->amount_minor, $reason, $this->gate->actorId($channel), null, self::credits($revoke, $period));
    }

    /**
     * Carries out a withdrawal declared at $withdrawnAt in the service-mode window: the pro-rata refund of the first
     * period, then access ends now.
     *
     * @throws SubscriptionRefused
     * @throws \Elcreator\aFinaSubscriptions\Security\Forbidden
     */
    public function withdraw(string $subscriptionId, string $withdrawnAt, string $reason, string $channel = 'manager', ?array $revoke = null): RefundReceipt
    {
        $this->gate->requireRefund();
        $reason = self::reason($reason);
        $row = self::notErased($this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found'));

        if (!Time::valid($withdrawnAt) || strcmp($withdrawnAt, Time::addMinutes($this->clock->now(), self::SKEW_MINUTES)) > 0) {
            throw new SubscriptionRefused('invalid_withdrawal_time');
        }

        $state = $this->window->state($subscriptionId, $withdrawnAt);

        if (($state['mode'] ?? null) === 'content') {
            throw new SubscriptionRefused('withdrawal_waived');
        }

        $due = $this->window->proRata($subscriptionId, $withdrawnAt) ?? throw new SubscriptionRefused('withdrawal_closed');
        $period = DB::table(PeriodSettler::TABLE)->where('uuid', $due['period_id'])->first() ?? throw new SubscriptionRefused('nothing_to_refund');

        return $this->run($row, $period, self::WITHDRAWAL, (int) $due['refund_minor'], $reason, $this->gate->actorId($channel), $withdrawnAt, self::credits($revoke, $period));
    }

    /**
     * Asks again for a period's refund that failed, or its provider cancel that did not go through, e.g. after the
     * kernel reported the failure once access had ended. Same kind, reason and amount due; a failed refund gets a new
     * key and what was refunded of the payment since is subtracted again, so nothing is refunded twice.
     *
     * @throws SubscriptionRefused
     * @throws \Elcreator\aFinaSubscriptions\Security\Forbidden
     */
    public function retry(string $subscriptionId, string $periodId, string $channel = 'manager'): RefundReceipt
    {
        $this->gate->requireRefund();
        $row = self::notErased($this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found'));
        $period = DB::table(PeriodSettler::TABLE)->where('uuid', $periodId)->where('subscription_id', $row->id)->first()
            ?? throw new SubscriptionRefused('nothing_to_retry');
        $refund = DB::table(self::TABLE)->where('period_id', $period->id)->first() ?? throw new SubscriptionRefused('nothing_to_retry');

        return $this->run($row, $period, (string) $refund->kind, (int) ($refund->due_minor ?? $refund->amount_minor), (string) $refund->reason,
            $this->gate->actorId($channel), $refund->withdrawn_at === null ? null : (string) $refund->withdrawn_at, $refund->revoke === null ? null : (string) $refund->revoke);
    }

    /** A subscription erased for a data subject has no member to end access for or to mail: refund its payment in aFina. */
    private static function notErased(object $row): object
    {
        return $row->erased_at === null ? $row : throw new SubscriptionRefused('erased');
    }

    /** @return list<object> the package refunds of a subscription, oldest first */
    public function forSubscription(int $subscriptionId): array
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->orderBy('id')->get()->all();
    }

    private function run(object $row, object $period, string $kind, int $wanted, string $reason, string $actor, ?string $withdrawnAt, ?string $revoke): RefundReceipt
    {
        $refund = $this->intent($row, $period, $kind, $wanted, $reason, $actor, $withdrawnAt, $revoke);

        // One refund row per period: a refund of the other kind recorded already is neither returned as this one nor topped up.
        if ($refund->kind !== $kind) {
            throw new SubscriptionRefused('refund_already_recorded');
        }

        if (!in_array($refund->status, [self::COVERED, RefundStatus::CONFIRMED, RefundStatus::FAILED], true)) {
            $refund = $this->ask($refund, $period);
        }

        if ($refund->status === RefundStatus::FAILED) {
            // Access ended already: billing must still stop, whatever the money does.
            if ($refund->ended_access_at !== null) {
                $this->cancel($row, $refund, $actor);
            }

            throw new SubscriptionRefused($refund->ended_access_at === null ? 'refund_failed' : 'refund_failed_after_end',
                $refund->error_code === null ? null : (string) $refund->error_code);
        }

        // The kernel holds the money (or nothing was left to return): access ends now, then billing.
        try {
            $row = $this->applier->revoke((int) $row->id, $this->clock->now(), $refund->kind === self::WITHDRAWAL ? 'withdrawn' : 'refunded', $actor);
        } catch (ErasedMeanwhile) {
            throw new SubscriptionRefused('erased');
        }

        DB::table(self::TABLE)->where('id', $refund->id)->whereNull('ended_access_at')->update(['ended_access_at' => (string) $row->revoked_at]);
        $cancel = $this->cancel($row, $refund, $actor);

        return new RefundReceipt((string) $refund->kind, (string) $row->uuid, (string) $period->uuid, (string) $refund->status, (int) $refund->amount_minor,
            (string) $refund->currency, $refund->refund_id === null ? null : (string) $refund->refund_id, $row->revoked_at !== null, $cancel);
    }

    /** The period's refund row: claimed now, or the one written before; a refused or failed one is renewed. */
    private function intent(object $row, object $period, string $kind, int $wanted, string $reason, string $actor, ?string $withdrawnAt, ?string $revoke): object
    {
        // Under the subscription lock: an erasure commits first (refused here) or finds the open intent and leaves it for review.
        return DB::transaction(function () use ($row, $period, $kind, $wanted, $reason, $actor, $withdrawnAt, $revoke) {
            try {
                $this->store->lockLive((int) $row->id);
            } catch (ErasedMeanwhile) {
                throw new SubscriptionRefused('erased');
            }

            return $this->writeIntent($row, $period, $kind, $wanted, $reason, $actor, $withdrawnAt, $revoke);
        }, 3);
    }

    private function writeIntent(object $row, object $period, string $kind, int $wanted, string $reason, string $actor, ?string $withdrawnAt, ?string $revoke): object
    {
        $existing = DB::table(self::TABLE)->where('period_id', $period->id)->first();

        // The kernel may have settled an open refund since: a failure found here is renewed below, never asked again.
        if ($existing !== null && in_array($existing->status, [RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN], true)
            && in_array($now = $this->current($existing), self::SETTLED, true)) {
            DB::table(self::TABLE)->where('id', $existing->id)->where('idempotency_key', $existing->idempotency_key)->where('status', $existing->status)
                ->update(['status' => $now, 'updated_at' => Carbon::now()]);
            $existing = DB::table(self::TABLE)->where('id', $existing->id)->first();
        }

        if ($existing !== null && !in_array($existing->status, [self::REFUSED, RefundStatus::FAILED], true)) {
            return $existing;
        }

        $due = min($wanted, (int) $period->amount_minor);
        $amount = max(0, $due - $this->held($period));
        $attempt = $existing === null ? 1 : (int) $existing->attempt + ($existing->status === RefundStatus::FAILED ? 1 : 0);
        $values = [
            'kind' => $kind,
            'due_minor' => $due,
            'amount_minor' => $amount,
            'attempt' => $attempt,
            'idempotency_key' => 'afsub:refund:' . $period->uuid . ':' . $attempt,
            'reason' => $reason,
            'actor_id' => substr($actor, 0, 64),
            'withdrawn_at' => $withdrawnAt,
            'revoke' => $revoke,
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
     * Asks the provider to stop billing now; access has already ended here. A confirmed cancel is not asked again. An
     * open one (requested, pending) is looked up once: canceled confirms it, a billing state observed after a recorded
     * pending answer fails it and asks again. A requested one has no answer recorded for its key yet, so billing never
     * fails it: once stale it is sent again with the same key, and a throw then records unknown. An unknown one is asked again with the same key (the kernel never sends it twice), a
     * rejected or failed one with a new key. Subscription states delivered later settle open ones too (reconcileCancels).
     * Not asked when a sibling refund row of the subscription has a confirmed or open cancel: recorded not_needed, and
     * asked with a new key on a later call once no sibling covers it any more while the provider may still bill.
     */
    private function cancel(object $row, object $refund, string $actor): string
    {
        if ($refund->provider_cancel === 'confirmed' || ($refund->provider_cancel === 'not_needed' && !self::cancelUncovered($refund, $row))) {
            return (string) $refund->provider_cancel;
        }

        // An unknown status (invoice paid before any state event) still bills until told otherwise: only canceled skips.
        if ($row->subscription_ref === null || $row->provider_status === SubscriptionContract::CANCELED) {
            return $this->claim($refund, 'not_needed', (int) $refund->cancel_attempt) ? 'not_needed' : $this->cancelState($refund);
        }

        try {
            $connection = ($this->connections)()->get((string) $row->connection_id);
            $context = new ExecutionContext((string) $row->environment, $connection->id(), $connection->accountKey(), IntegrationEvent::newId(), substr($actor, 0, 64));
        } catch (\Throwable) {
            $context = null;
        }

        if (in_array($refund->provider_cancel, self::CANCEL_OPEN, true)) {
            // A stale claim goes on without a connection: recorded as an error, so the operator hears of it.
            if ($context === null) {
                if (!$this->stale($refund)) {
                    return (string) $refund->provider_cancel;
                }
            } else {
                $refund = $this->lookUp($row, $refund, $context);
            }

            if ($refund->provider_cancel !== 'failed' && !$this->stale($refund)) {
                return (string) $refund->provider_cancel;
            }
        }

        $attempt = max(1, (int) $refund->cancel_attempt + (in_array($refund->provider_cancel, ['rejected', 'error', 'failed', 'not_needed'], true) ? 1 : 0));

        // A stale claim the read did not settle keeps its attempt, so its key: the kernel never sends one key twice.
        // Claims the attempt against the row as read: a concurrent click or a state applied meanwhile wins. Under the
        // subscription's lock, so two refund rows of one subscription never both send a cancel.
        $lease = $this->clock->now();
        $claimed = DB::transaction(function () use ($row, $refund, $attempt, $lease) {
            DB::table(SubscriptionStore::TABLE)->where('id', $row->id)->lockForUpdate()->first();
            $covered = DB::table(self::TABLE)->where('subscription_id', $row->id)->where('id', '<>', $refund->id)
                ->whereIn('provider_cancel', self::CANCEL_COVERS)->exists();

            return $covered ? ($this->claim($refund, 'not_needed', (int) $refund->cancel_attempt) ? 'not_needed' : null)
                : ($this->claim($refund, 'requested', $attempt, $lease) ? 'requested' : null);
        });

        if ($claimed !== 'requested') {
            return $claimed ?? $this->cancelState($refund);
        }

        // A failure of this call says nothing of the stale claim's own send, which may have reached the provider.
        $resend = $refund->provider_cancel === 'requested';

        try {
            $answer = ($this->recurring)()->cancel($context ?? throw new \RuntimeException('No connection.'), (string) $row->subscription_ref, false, 'afsub:refund_cancel:' . $refund->uuid . ':' . $attempt);
        } catch (\Throwable) {
            return $this->answered($refund, $attempt, $lease, $resend ? 'unknown' : 'error');
        }

        return $this->answered($refund, $attempt, $lease, match ($answer->status) {
            OutcomeStatus::CONFIRMED => 'confirmed',
            OutcomeStatus::PENDING => 'pending',
            OutcomeStatus::REJECTED => 'rejected',
            default => 'unknown',
        });
    }

    /** Whether a cancel recorded not_needed must be asked after all: billing may go on and no sibling cancel covers it now. */
    public static function cancelUncovered(object $refund, object $row): bool
    {
        return $refund->provider_cancel === 'not_needed' && $row->subscription_ref !== null && $row->provider_status !== SubscriptionContract::CANCELED
            && !DB::table(self::TABLE)->where('subscription_id', $row->id)->where('id', '<>', $refund->id)->whereIn('provider_cancel', self::CANCEL_COVERS)->exists();
    }

    /** Reads the provider subscription once to settle an open cancel; returns the refund row as it stands after. */
    private function lookUp(object $row, object $refund, ExecutionContext $context): object
    {
        try {
            $state = ($this->recurring)()->subscription($context, (string) $row->subscription_ref);
            // Read now, so after the request whatever time the provider puts on it.
            self::reconcileCancels((int) $row->id, $state->status, $state->observedAt, (int) $refund->id, true);
        } catch (\Throwable) {
            // Not readable now: the open cancel stays open until a state arrives or the next attempt.
        }

        return DB::table(self::TABLE)->where('id', $refund->id)->first();
    }

    /** Whether the cancel was claimed long enough ago that its call must have stopped before an answer was recorded. */
    private function stale(object $refund): bool
    {
        return $refund->provider_cancel === 'requested' && $refund->cancel_requested_at !== null
            && strcmp((string) $refund->cancel_requested_at, Time::addMinutes($this->clock->now(), -self::CANCEL_STALE_MINUTES)) < 0;
    }

    /**
     * Refunds that ended access but whose provider cancel was never asked: the process stopped in between. Access
     * ended once ended_access_at is set, or once the subscription is revoked while the refund was held (a stop right
     * after revoke(), before ended_access_at was written).
     */
    public static function unrequestedCancels(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE . ' as r')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'r.subscription_id')
            ->whereNull('r.provider_cancel')
            ->where(static fn ($q) => $q->whereNotNull('r.ended_access_at')
                ->orWhere(static fn ($h) => $h->whereNotNull('s.revoked_at')->whereIn('r.status', self::HELD)))
            ->select('r.*');
    }

    /** Whether this refund ended access and its provider cancel was never asked (see unrequestedCancels()). */
    public static function cancelUnrequested(object $refund, object $subscription): bool
    {
        return $refund->provider_cancel === null
            && ($refund->ended_access_at !== null || ($subscription->revoked_at !== null && in_array($refund->status, self::HELD, true)));
    }

    /**
     * From the tick: asks the provider cancel of a refund that ended access before the process stopped, once, and
     * recovers a claimed cancel whose call stopped before its answer (stale). Only cancel(), never the refund: no money
     * moves here. A cancel answered rejected or failed leaves this list and waits for a manager's Retry.
     *
     * A row that throws is skipped and counted (resumeFailures()), never stopping the others. Each pass attempts at
     * most $limit rows per scan, failures included, so a persistent error keeps a tick bounded; a failed row is stamped
     * and sorts after the rows not yet failed, so the next ticks reach later rows and then retry the oldest failures.
     *
     * @return int cancels asked or settled
     */
    public function resumeCancels(int $limit = 100): int
    {
        $count = 0;
        $this->resumeFailures = 0;
        $now = $this->clock->now();
        $order = static fn ($q, string $col) => $q->orderByRaw("case when {$col} is null then 0 else 1 end")->orderBy($col)->orderBy($col === 'cancel_resume_failed_at' ? 'id' : 'r.id');

        // The stale list is read after the first pass: a cancel that pass asked has left it.
        $scans = [
            true => static fn () => $order(self::unrequestedCancels(), 'r.cancel_resume_failed_at'),
            false => fn () => $order(DB::table(self::TABLE)->where('provider_cancel', 'requested')
                ->where('cancel_requested_at', '<', Time::addMinutes($now, -self::CANCEL_STALE_MINUTES)), 'cancel_resume_failed_at'),
        ];

        foreach ($scans as $fresh => $scan) {
            foreach ($scan()->limit($limit)->get() as $refund) {
                try {
                    $row = $this->store->find((int) $refund->subscription_id);

                    if ($row === null) {
                        $this->stampResumeFailure((int) $refund->id, $now);

                        continue;
                    }

                    if ($fresh && $refund->ended_access_at === null) {
                        DB::table(self::TABLE)->where('id', $refund->id)->whereNull('ended_access_at')->update(['ended_access_at' => (string) $row->revoked_at]);
                    }

                    $this->cancel($row, $refund, Ticker::ACTOR);
                    $count++;
                } catch (\Throwable) {
                    $this->resumeFailures++;
                    $this->stampResumeFailure((int) $refund->id, $now);
                }
            }
        }

        return $count;
    }

    private function stampResumeFailure(int $id, string $now): void
    {
        try {
            DB::table(self::TABLE)->where('id', $id)->update(['cancel_resume_failed_at' => $now]);
        } catch (\Throwable) {
            // The row stays first in line; the pass is bounded either way.
        }
    }

    /** Rows the last resumeCancels() skipped because they threw. */
    public function resumeFailures(): int
    {
        return $this->resumeFailures;
    }

    /**
     * From the tick: records refunds the kernel reports settled after they ended access, so each failure is seen once
     * (health, operator mail) whether or not a manager opens the member page, and confirmed ones are not asked again.
     *
     * A refund whose record cannot be read is skipped and counted (lookupFailures()), never blocking the others.
     *
     * @return int refunds found failed
     */
    public function settleFailures(): int
    {
        $count = 0;
        $this->lookupFailures = 0;
        // All of them, as health reads them: few, and a page limit could starve those after it.
        $open = DB::table(self::TABLE)->whereIn('status', [RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN])
            ->whereNotNull('ended_access_at')->whereNotNull('refund_id')->lazyById(200);

        foreach ($open as $refund) {
            try {
                $record = $this->record($refund);
            } catch (\Throwable) {
                $this->lookupFailures++;

                continue;
            }

            // Confirmed ones are recorded too, so settled rows leave this scan; only failures are counted.
            if (in_array($record?->status, self::SETTLED, true)) {
                $failed = $record->status === RefundStatus::FAILED;
                $updated = DB::table(self::TABLE)->where('id', $refund->id)->where('idempotency_key', $refund->idempotency_key)->where('status', $refund->status)
                    ->update(['status' => $record->status, 'error_code' => !$failed || $record->errorCode === null ? null : substr((string) $record->errorCode, 0, 64),
                        'updated_at' => Carbon::now()]);
                $count += $failed ? $updated : 0;
            }
        }

        return $count;
    }

    /** Refunds the last settleFailures() scan skipped because their kernel record could not be read. */
    public function lookupFailures(): int
    {
        return $this->lookupFailures;
    }

    private function claim(object $refund, string $answer, int $attempt, ?string $lease = null): bool
    {
        return DB::table(self::TABLE)->where('id', $refund->id)->where('cancel_attempt', $refund->cancel_attempt)
            ->where(static fn ($q) => $refund->provider_cancel === null ? $q->whereNull('provider_cancel') : $q->where('provider_cancel', $refund->provider_cancel))
            // A requested claim also by its lease: two ticks reclaiming one stale claim must not both send.
            ->when($refund->provider_cancel === 'requested', static fn ($q) => $refund->cancel_requested_at === null
                ? $q->whereNull('cancel_requested_at') : $q->where('cancel_requested_at', $refund->cancel_requested_at))
            ->update(['provider_cancel' => $answer, 'cancel_attempt' => $attempt, 'updated_at' => Carbon::now()]
                + ($answer === 'requested' ? ['cancel_requested_at' => $lease ?? $this->clock->now()] : [])) === 1;
    }

    /**
     * Records the answer unless a state applied during the call settled the attempt already. Only under the lease this
     * call claimed: a stale claim reclaimed by another call keeps the key, so the attempt alone does not tell them apart.
     */
    private function answered(object $refund, int $attempt, string $lease, string $answer): string
    {
        DB::table(self::TABLE)->where('id', $refund->id)->where('cancel_attempt', $attempt)->where('provider_cancel', 'requested')->where('cancel_requested_at', $lease)
            ->update(['provider_cancel' => $answer, 'updated_at' => Carbon::now()]);

        return $this->cancelState($refund);
    }

    private function cancelState(object $refund): string
    {
        return (string) DB::table(self::TABLE)->where('id', $refund->id)->value('provider_cancel');
    }

    /**
     * Follows the provider cancels of a subscription's refunds with a state of the provider subscription: canceled
     * settles any unfinished one, active or past_due observed after the cancel was asked fails an answered one (the
     * member is still billed; the operator asks again with a new key).
     */
    public static function reconcileCancels(int $subscriptionId, string $status, string $observedAt, ?int $refundId = null, bool $readNow = false): int
    {
        $query = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->when($refundId !== null, static fn ($q) => $q->where('id', $refundId));

        return match ($status) {
            SubscriptionContract::CANCELED => $query->whereIn('provider_cancel', [...self::CANCEL_OPEN, ...self::CANCEL_FAILED])
                ->update(['provider_cancel' => 'confirmed', 'updated_at' => Carbon::now()]),
            // Not requested: no answer is recorded for its key, the call may still be on its way.
            SubscriptionContract::ACTIVE, SubscriptionContract::PAST_DUE => $query->whereIn('provider_cancel', ['pending', 'unknown', 'confirmed'])
                ->when(!$readNow, static fn ($q) => $q->whereNotNull('cancel_requested_at')->where('cancel_requested_at', '<', $observedAt))
                ->update(['provider_cancel' => 'failed', 'updated_at' => Carbon::now()]),
            default => 0,
        };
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

        return $this->record($refund)?->status ?? (string) $refund->status;
    }

    /**
     * Links the period's own refund still lacking its kernel id to $refundId when the kernel's record of that refund
     * carries the row's key, however long the answer took: the linked row; false when the record carries another key
     * (not this refund); null without such a row, record or key.
     */
    public function link(object $period, string $refundId): object|false|null
    {
        $open = DB::table(self::TABLE)->where('period_id', $period->id)->whereNull('refund_id')
            ->whereIn('status', [self::INTENT, RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN])->first();

        if ($open === null) {
            return null;
        }

        foreach (($this->queries)()->forPayment((string) $open->payment_id) as $record) {
            if ($record->uuid !== $refundId) {
                continue;
            }

            // A refund recorded from a provider fact carries no key: the caller's waiting window decides, as before.
            if ($record->idempotencyKey === null) {
                return null;
            }

            if ($record->idempotencyKey !== $open->idempotency_key) {
                return false;
            }

            // Only the attempt as read: ask() records the same id once its answer comes.
            DB::table(self::TABLE)->where('id', $open->id)->whereNull('refund_id')->where('idempotency_key', $open->idempotency_key)
                ->update(['refund_id' => $refundId, 'updated_at' => Carbon::now()]);

            return DB::table(self::TABLE)->where('refund_id', $refundId)->first() ?? false;
        }

        return null;
    }

    /** aFina's record of a package refund the kernel took, or null. */
    private function record(object $refund): ?object
    {
        foreach (($this->queries)()->forPayment((string) $refund->payment_id) as $record) {
            if ($record->uuid === $refund->refund_id) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The manager's credits decision as stored: kind => units from 0 to what is left of the period's allowance of that
     * kind, or null to decide once the refund is confirmed. Checked before anything is refunded.
     *
     * @param array<string, mixed>|null $revoke
     * @throws SubscriptionRefused
     */
    private static function credits(?array $revoke, object $period): ?string
    {
        if ($revoke === null) {
            return null;
        }

        $clean = [];

        foreach ($revoke as $kind => $units) {
            $left = is_string($kind) ? Revocations::left((int) $period->id, $kind) : null;

            if ($left === null || filter_var($units, FILTER_VALIDATE_INT) === false || (int) $units < 0 || (int) $units > $left) {
                throw new SubscriptionRefused('revoke_out_of_range');
            }

            $clean[$kind] = (int) $units;
        }

        return json_encode($clean, JSON_FORCE_OBJECT);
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

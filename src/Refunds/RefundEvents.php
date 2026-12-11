<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFinaSubscriptions\Mail\Mails;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Subscriptions\ErasedMeanwhile;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Illuminate\Support\Facades\DB;

/**
 * The kernel's refund events about this package's periods: a confirmed refund (PaymentRefunded) records what it
 * may take back of the period's allowance (Revocations), decided at once when this package sent it with the
 * manager's number, else waiting for the manager.
 */
final class RefundEvents
{
    /** How long an own refund still being asked may lack its kernel id, when the kernel has no record of its key, before a refund of its period counts as outside. */
    public const LINK_WAIT_MINUTES = 15;

    /** The kernel's key of a refund it sends for an approved request. */
    public const REQUEST_KEY = 'afina.refund_request:';

    /** Requests of this package carry this source; only their decisions are mailed. */
    public const SOURCE = 'afinasubscriptions';

    /**
     * @param int $bankDays aFina finance.refund_bank_days: business days a refund usually takes to reach the buyer
     * @param \Closure(): Refunds $refunds
     */
    public function __construct(private Revocations $revocations, private Clock $clock, private Mails $mails, private \Closure $refunds,
        private int $bankDays = 10)
    {
    }

    private function refunds(): Refunds
    {
        return ($this->refunds)();
    }

    /**
     * @return array<string, mixed> receipt
     * @throws RefundNotLinkedYet the package's own refund of the period has no kernel id yet: deliver again later
     * @throws PeriodNotRecordedYet a subscription payment whose period is not recorded or linked yet: deliver again later
     */
    public function refunded(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $period = $this->period($event);

        if ($period === null) {
            return ['skipped' => 'not_a_period'];
        }

        if (self::erased($period)) {
            return ['skipped' => 'erased'];
        }

        $refundId = (string) $p['refund_id'];
        $own = DB::table(Refunds::TABLE)->where('refund_id', $refundId)->first();

        if ($own === null) {
            // The kernel's record names the key of an own refund whose answer is late, so it is never taken as outside.
            try {
                $linked = $this->refunds()->link($period, $refundId);
            } catch (\Throwable) {
                throw new RefundNotLinkedYet("The package refund of period {$period->uuid} could not be matched yet.");
            }

            $own = is_object($linked) ? $linked : null;

            if ($linked === null && DB::table(Refunds::TABLE)->where('period_id', $period->id)->whereNull('refund_id')
                ->whereIn('status', [Refunds::INTENT, RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN])
                ->where('updated_at', '>', Carbon::now()->subMinutes(self::LINK_WAIT_MINUTES))->exists()) {
                throw new RefundNotLinkedYet("The package refund of period {$period->uuid} has no aFina refund id yet.");
            }
        }

        $decision = $own?->revoke === null ? null : (array) json_decode((string) $own->revoke, true);
        $at = Time::canonical($p['refunded_at'] ?? null) ?? $event->occurred_at;

        try {
            $rows = $this->revocations->observe($refundId, $period, (int) $p['amount_minor'], $own === null ? Revocations::OUTSIDE : Revocations::PACKAGE,
                $decision, (string) ($own->actor_id ?? ''), (string) ($own->reason ?? ''), (string) $at);
        } catch (ErasedMeanwhile) {
            return ['skipped' => 'erased'];
        }

        // The buyer hears of a refund this package sent; one of a request is told by its decision.
        if ($own !== null && !str_starts_with((string) $own->idempotency_key, self::REQUEST_KEY)) {
            $credits = [];

            foreach ($rows as $row) {
                if ($row->status === Revocations::DECIDED && (int) $row->revoke > 0) {
                    $credits[(string) $row->kind] = (int) $row->revoke;
                }
            }

            $this->mails->queue((int) $period->subscription_id, Mails::REFUNDED, $refundId, ['amount_minor' => (int) $p['amount_minor'],
                'currency' => (string) $p['currency'], 'full' => (int) $p['amount_minor'] >= (int) $period->amount_minor, 'bank_days' => $this->bankDays]
                + ($credits === [] ? [] : ['credits' => $credits]));
        }

        return ['revocations' => count($rows)];
    }

    /** @return array<string, mixed> receipt */
    public function decided(IntegrationEvent $event): array
    {
        $p = $event->payload;

        if ($p['source'] !== self::SOURCE) {
            return ['skipped' => 'other_source'];
        }

        $period = DB::table(PeriodSettler::TABLE)->whereNotNull('subscription_id')->where('payment_id', (string) $p['payment_id'])->first();

        if ($period === null) {
            return ['skipped' => 'not_a_period'];
        }

        if (self::erased($period)) {
            return ['skipped' => 'erased'];
        }

        $approved = $p['decision'] === 'approved';
        $receipt = [];

        // An approved withdrawal ends the contract: access ends and billing stops, once the kernel holds the money.
        if ($approved && $p['reason_code'] === 'withdrawal' && in_array($p['refund_status'] ?? null, Refunds::HELD, true)) {
            try {
                $receipt['provider_cancel'] = $this->refunds()->approvedWithdrawal($period, (string) $p['request_id'], isset($p['refund_id']) ? (string) $p['refund_id'] : null,
                    (string) $p['refund_status'], (int) $p['amount_minor'], (string) ($p['decided_by'] ?? ''), $event->occurred_at);
            } catch (ErasedMeanwhile) {
                return ['skipped' => 'erased'];
            }
        }

        // The provider refused the approved refund: no money goes back, so no mail says it does.
        if ($approved && ($p['refund_status'] ?? null) === RefundStatus::FAILED) {
            return ['skipped' => 'refund_failed'];
        }

        // Queued under the subscription lock: false once erased.
        $queued = $this->mails->queue((int) $period->subscription_id, Mails::REFUND_DECIDED, (string) $p['request_id'], [
            'decision' => (string) $p['decision'],
            'amount_minor' => (int) $p['amount_minor'],
            'currency' => (string) $p['currency'],
            'reason' => $approved ? null : mb_substr((string) ($p['reason'] ?? ''), 0, 500),
            'bank_days' => $approved ? (int) ($p['bank_days'] ?? $this->bankDays) : null,
        ]);

        return $receipt + ['mail' => $queued];
    }

    /** Its subscription was erased for a data subject: no credits to take back and no one to mail. */
    private static function erased(object $period): bool
    {
        return DB::table(SubscriptionStore::TABLE)->where('id', $period->subscription_id)->whereNotNull('erased_at')->exists();
    }

    /**
     * The linked period a refund event is about: by the subscription invoice, else by the aFina payment.
     *
     * @throws PeriodNotRecordedYet
     */
    private function period(IntegrationEvent $event): ?object
    {
        $p = $event->payload;
        $query = static fn () => DB::table(PeriodSettler::TABLE);
        $invoice = is_string($p['invoice_ref'] ?? null) && $p['invoice_ref'] !== '' ? $p['invoice_ref'] : null;
        $period = null;

        if ($invoice !== null && $event->connection_id !== null) {
            $period = $query()->where('connection_id', $event->connection_id)->where('invoice_ref', $invoice)->first();
        }

        $period ??= $query()->where('payment_id', (string) $p['payment_id'])->first();

        // The kernel names the invoice only for a subscription payment; the subscription consumer may not have got to it.
        if (($period === null && $invoice !== null) || ($period !== null && $period->subscription_id === null && $period->status === PeriodSettler::UNLINKED)) {
            throw new PeriodNotRecordedYet('The subscription period of payment ' . $p['payment_id'] . ' is not recorded yet.');
        }

        return $period?->subscription_id === null ? null : $period;
    }
}

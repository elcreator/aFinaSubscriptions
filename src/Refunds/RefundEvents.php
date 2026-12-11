<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Refunds\RefundStatus;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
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
    /** How long an own refund still being asked may lack its kernel id before a refund of its period counts as outside. */
    public const LINK_WAIT_MINUTES = 15;

    public function __construct(private Revocations $revocations, private Clock $clock)
    {
    }

    /**
     * @return array<string, mixed> receipt
     * @throws RefundNotLinkedYet the package's own refund of the period has no kernel id yet: deliver again later
     */
    public function refunded(IntegrationEvent $event): array
    {
        $p = $event->payload;
        $period = $this->period($event);

        if ($period === null) {
            return ['skipped' => 'not_a_period'];
        }

        $refundId = (string) $p['refund_id'];
        $own = DB::table(Refunds::TABLE)->where('refund_id', $refundId)->first();

        if ($own === null && DB::table(Refunds::TABLE)->where('period_id', $period->id)->whereNull('refund_id')
            ->whereIn('status', [Refunds::INTENT, RefundStatus::REQUESTED, RefundStatus::PENDING, RefundStatus::UNKNOWN])
            ->where('updated_at', '>', Carbon::parse(Time::addMinutes($this->clock->now(), -self::LINK_WAIT_MINUTES)))->exists()) {
            throw new RefundNotLinkedYet("The package refund of period {$period->uuid} has no aFina refund id yet.");
        }

        $decision = $own?->revoke === null ? null : (array) json_decode((string) $own->revoke, true);
        $at = Time::canonical($p['refunded_at'] ?? null) ?? $event->occurred_at;
        $rows = $this->revocations->observe($refundId, $period, (int) $p['amount_minor'], $own === null ? Revocations::OUTSIDE : Revocations::PACKAGE,
            $decision, (string) ($own->actor_id ?? ''), (string) ($own->reason ?? ''), (string) $at);

        return ['revocations' => count($rows)];
    }

    /** @return array<string, mixed> receipt */
    public function decided(IntegrationEvent $event): array
    {
        return ['skipped' => 'not_handled'];
    }

    /** The accepted period a refund event is about: by the subscription invoice, else by the aFina payment. */
    private function period(IntegrationEvent $event): ?object
    {
        $p = $event->payload;
        $query = static fn () => DB::table(PeriodSettler::TABLE)->whereNotNull('subscription_id');
        $period = null;

        if (is_string($p['invoice_ref'] ?? null) && $p['invoice_ref'] !== '' && $event->connection_id !== null) {
            $period = $query()->where('connection_id', $event->connection_id)->where('invoice_ref', $p['invoice_ref'])->first();
        }

        return $period ?? $query()->where('payment_id', (string) $p['payment_id'])->first();
    }
}

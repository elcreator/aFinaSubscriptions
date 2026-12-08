<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Illuminate\Support\Facades\DB;

/**
 * The consumer's withdrawal window of a subscription and what they owe on withdrawal. Read only: the withdrawal
 * function of the online interface (LB-SK-CONSUMER-20A) and the refund are carried out elsewhere (R02).
 *
 * - The window opens when the contract is concluded (the first, `create` period) and lasts the period recorded
 *   with the consent (LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1). It arises once per contract: renewals and plan changes
 *   open none (LB-CJEU-C-565-22).
 * - In `service` mode the consumer may withdraw in the window and pays for what was actually provided
 *   (LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5), by default pro rata temporis (LB-CJEU-C-641-19).
 * - In `content` mode the waiver given at checkout ends the right once access starts (LB-EU-CRD-16-M,
 *   LB-SK-CONSUMER-19-1-M): the window is never open.
 */
final class WithdrawalWindow
{
    public function __construct(private Consents $consents, private SubscriptionStore $store, private Clock $clock)
    {
    }

    /**
     * @return array{mode: string, concluded_at: ?string, closes_at: ?string, open: bool, reason: string}|null null for an unknown
     *         subscription or one without a consent
     */
    public function state(string $subscriptionUuid, ?string $at = null): ?array
    {
        $row = $this->store->findByUuid($subscriptionUuid);
        $consent = $row === null ? null : $this->consents->forSubscription((int) $row->id);

        if ($consent === null) {
            return null;
        }

        $first = $this->firstPeriod((int) $row->id);
        $concluded = $first === null ? null : (string) ($first->period_start ?? $first->paid_at);
        $closes = $concluded === null ? null : Time::addDays($concluded, $consent['period_days']);
        $at ??= $this->clock->now();
        $reason = match (true) {
            $consent['mode'] !== 'service' => 'waived',
            $closes === null => 'not_concluded',
            strcmp($at, (string) $concluded) < 0 => 'before_conclusion',
            strcmp($at, $closes) >= 0 => 'expired',
            default => 'open',
        };

        return ['mode' => $consent['mode'], 'concluded_at' => $concluded, 'closes_at' => $closes, 'open' => $reason === 'open', 'reason' => $reason];
    }

    /**
     * What the consumer owes for the first period when withdrawing at $withdrawnAt, pro rata temporis, and the
     * rest to refund. Null when the window is not open then (content mode included).
     *
     * @return array{period_id: string, order_source: ?string, order_id: ?string, currency: string, amount_minor: int, charge_minor: int,
     *     refund_minor: int, used_seconds: int, total_seconds: int}|null
     */
    public function proRata(string $subscriptionUuid, string $withdrawnAt): ?array
    {
        if (!Time::valid($withdrawnAt) || !($this->state($subscriptionUuid, $withdrawnAt)['open'] ?? false)) {
            return null;
        }

        $first = $this->firstPeriod((int) $this->store->findByUuid($subscriptionUuid)->id);

        if ($first === null || $first->period_start === null || $first->period_end === null) {
            return null;
        }

        $amount = (int) $first->amount_minor;
        $total = max(1, Time::seconds((string) $first->period_start, (string) $first->period_end));
        $used = min($total, max(0, Time::seconds((string) $first->period_start, $withdrawnAt)));
        // Half up, in whole minor units: charge + refund = amount.
        $charge = intdiv(2 * $amount * $used + $total, 2 * $total);

        return [
            'period_id' => (string) $first->uuid,
            'order_source' => $first->order_source,
            'order_id' => $first->order_id,
            'currency' => (string) $first->currency,
            'amount_minor' => $amount,
            'charge_minor' => $charge,
            'refund_minor' => $amount - $charge,
            'used_seconds' => $used,
            'total_seconds' => $total,
        ];
    }

    /** The accepted period that concluded the contract. */
    private function firstPeriod(int $subscriptionId): ?object
    {
        return DB::table(PeriodSettler::TABLE)->where('subscription_id', $subscriptionId)->where('billing_reason', 'create')
            ->whereIn('status', PeriodSettler::ACCEPTED)->orderBy('id')->first();
    }
}

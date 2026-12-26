<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use EvolutionCMS\Support\SiteTimezone;
use Illuminate\Support\Facades\DB;

/**
 * The consumer's withdrawal window of a subscription and what they owe on withdrawal. The
 * withdrawal function of the online interface (LB-SK-CONSUMER-20A) and the refund are carried out elsewhere (R02).
 *
 * - The window opens when the contract is concluded (the first, `create` period) and lasts the period recorded
 *   with the consent (LB-EU-CRD-9-1, LB-SK-CONSUMER-20-1). It arises once per contract: renewals and plan changes
 *   open none (LB-CJEU-C-565-22).
 * - The day of the contract does not count and the window ends with the last hour of the last day
 *   (LB-EU-REG-1182-3, LB-SK-CIVIL-122), taken in the time zone kept with the consent. A last day that is a Saturday, a Sunday or a
 *   public holiday in the seller's or the buyer's country moves on to the next working day in both
 *   (LB-EU-REG-1182-3-4). An end shown to the customer is
 *   kept with the consent and never made earlier by another zone or holiday list.
 * - In `service` mode the consumer may withdraw in the window and pays for what was actually provided
 *   (LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5), by default pro rata temporis (LB-CJEU-C-641-19).
 * - In `content` mode the waiver given at checkout ends the right once access starts (LB-EU-CRD-16-M,
 *   LB-SK-CONSUMER-19-1-M): the window is never open.
 */
final class WithdrawalWindow
{
    public function __construct(private Consents $consents, private SubscriptionStore $store, private Clock $clock,
        private Holidays $holidays = new Holidays())
    {
    }

    /**
     * `closes_at` is the first moment after the window, `last_day` its last day in `zone`.
     *
     * @param bool $keep the end is shown to the customer or decides their withdrawal: it is kept. False for staff reads.
     *
     * @return array{mode: string, concluded_at: ?string, closes_at: ?string, last_day: ?string, zone: string, open: bool, reason: string}|null
     *         null for an unknown subscription or one without a consent
     */
    public function state(string $subscriptionUuid, ?string $at = null, bool $keep = true): ?array
    {
        $row = $this->store->findByUuid($subscriptionUuid);
        $consent = $row === null ? null : $this->consents->forSubscription((int) $row->id);

        if ($consent === null) {
            return null;
        }

        $first = $this->firstPeriod((int) $row->id);
        $concluded = $first === null ? null : (string) ($first->period_start ?? $first->paid_at);
        $zone = SiteTimezone::isValid($consent['day_zone']) ? $consent['day_zone'] : Consents::siteZone();
        $closes = $concluded === null ? null : $this->closes((int) $row->id, $consent, $concluded, $zone, $keep);
        $at ??= $this->clock->now();
        $reason = match (true) {
            $consent['mode'] !== 'service' => 'waived',
            $closes === null => 'not_concluded',
            strcmp($at, (string) $concluded) < 0 => 'before_conclusion',
            strcmp($at, $closes) >= 0 => 'expired',
            default => 'open',
        };

        return ['mode' => $consent['mode'], 'concluded_at' => $concluded, 'closes_at' => $closes,
            'last_day' => $closes === null ? null : self::local($closes, $zone)->modify('-1 second')->format('Y-m-d'), 'zone' => $zone, 'open' => $reason === 'open', 'reason' => $reason];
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

    /** @param array<string, mixed> $consent */
    private function closes(int $subscriptionId, array $consent, string $concluded, string $zone, bool $keep): string
    {
        $days = $consent['period_days'];

        // No withdrawal period configured: nothing to extend.
        if ($days === 0) {
            return $concluded;
        }

        $last = (new \DateTimeImmutable(self::local($concluded, $zone)->format('Y-m-d') . ' 12:00:00', new \DateTimeZone('UTC')))->modify("+{$days} days");
        $last = $this->holidays->workingDay($last->format('Y-m-d'), array_values(array_filter([$this->holidays->seller, $consent['buyer_country']])));
        $next = (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
        $ends = (new \DateTimeImmutable($next . ' 00:00:00', new \DateTimeZone($zone)))->getTimestamp();

        // Shown before this rule as days of 24 hours, up to an hour later when the clocks went forward meanwhile.
        if ($consent['day_zone_from'] !== Consents::RECORDED) {
            $ends = max($ends, (int) ceil((float) self::local(Time::addDays($concluded, $days), 'UTC')->format('U.v')));
        }

        $ends = $keep ? $this->consents->keepEnd($subscriptionId, $consent['withdrawal_ends_ts'], $ends) : max($ends, $consent['withdrawal_ends_ts'] ?? 0);

        return Timestamp::format(new \DateTimeImmutable('@' . $ends));
    }

    private static function local(string $time, string $zone): \DateTimeImmutable
    {
        return Timestamp::parse($time)->setTimezone(new \DateTimeZone($zone));
    }

    /** The accepted period that concluded the contract. */
    private function firstPeriod(int $subscriptionId): ?object
    {
        return DB::table(PeriodSettler::TABLE)->where('subscription_id', $subscriptionId)->where('billing_reason', 'create')
            ->whereIn('status', PeriodSettler::ACCEPTED)->orderBy('id')->first();
    }
}

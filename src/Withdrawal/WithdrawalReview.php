<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Elcreator\aFina\Finance\Refunds\RefundRequests;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\Periods\PeriodSettler;
use Elcreator\aFinaSubscriptions\Refunds\RefundEvents;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Illuminate\Support\Facades\DB;

/** What a person has to look at about withdrawal periods: missing holiday lists, and withdrawals refused too early. Refunds nothing. */
final class WithdrawalReview
{
    /** The member asked to withdraw and was refused; the period as counted now was still open then. */
    public const REFUSED = 'refused';
    /** Counted to the minute before: the subscription was canceled after that end and before the lawful one. */
    public const CANCELED = 'canceled';
    /** Counted to the minute before: a refusal between the two ends was not recorded, so it can be neither shown nor ruled out. */
    public const POSSIBLE = 'possible';

    /** @param \Closure(): RefundRequests $requests */
    public function __construct(private WithdrawalWindow $window, private Holidays $holidays, private Settings $settings, private Clock $clock,
        private \Closure $requests)
    {
    }

    /**
     * What is missing to extend the periods that may still run by every public holiday. Weekends and the lists that are
     * known extend them all the same. Null when the site sells under the content waiver only.
     *
     * @return array{seller_country: ?string, missing_lists: list<string>, unknown_buyers: int, invalid: list<string>}|null
     */
    public function holidays(?string $environment = null): ?array
    {
        $now = $this->clock->now();
        // Each consent by the period recorded with it, which may be longer than the configured one, plus room for the
        // holidays after it. It runs from the first paid period, which a delayed payment starts long after the consent.
        $service = DB::table(Consents::TABLE)->where('mode', 'service')
            ->when($environment !== null, static fn ($q) => $q->where('environment', $environment));
        $periods = (clone $service)->distinct()->pluck('period_days')->all();
        $rows = (clone $service)->where(static function ($q) use ($periods, $now): void {
            $q->whereRaw('1 = 0');

            foreach ($periods as $days) {
                $since = Time::addDays($now, -((int) $days + 30));
                $q->orWhere(static fn ($p) => $p->where('period_days', $days)->where(static fn ($s) => $s->where('accepted_at', '>=', $since)
                    ->orWhereIn('subscription_id', DB::table(PeriodSettler::TABLE)->select('subscription_id')->where('billing_reason', 'create')
                        ->whereIn('status', PeriodSettler::ACCEPTED)->whereRaw('coalesce(period_start, paid_at) >= ?', [$since]))));
            }
        });

        if ($this->settings->subscriptionMode !== 'service' && !(clone $rows)->exists()) {
            return null;
        }

        $countries = array_values(array_unique(array_filter([$this->holidays->seller,
            ...(clone $rows)->whereNotNull('buyer_country')->distinct()->orderBy('buyer_country')->pluck('buyer_country')->all()])));
        $longest = max($this->settings->withdrawalDays, (int) (clone $rows)->max('period_days'));
        $years = array_unique([(int) substr($now, 0, 4), (int) substr(Time::addDays($now, $longest), 0, 4)]);

        return [
            'seller_country' => $this->holidays->seller,
            'missing_lists' => array_values(array_filter($countries,
                fn (string $country): bool => array_filter($years, fn (int $year): bool => !$this->holidays->knows($country, $year)) !== [])),
            'unknown_buyers' => (clone $rows)->whereNull('buyer_country')->count(),
            'invalid' => $this->holidays->invalid(),
        ];
    }

    /**
     * Subscriptions whose member was, or may have been, refused as `withdrawal_closed` although the period as counted
     * now was open. Those withdrawn, refunded with the end of access, erased or already asked for in aFina are left out.
     *
     * @return list<array{subscription_id: string, user_id: string, why: string, at: ?string, counted_before: string, closes_at: string, zone: string}>
     */
    public function refused(?string $environment = null): array
    {
        $out = [];
        $now = $this->clock->now();

        DB::table(Consents::TABLE . ' as c')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'c.subscription_id')
            ->where('c.mode', 'service')->whereNull('s.revoked_at')->whereNull('s.erased_at')
            ->when($environment !== null, static fn ($q) => $q->where('c.environment', $environment))
            ->select(['c.id', 'c.subscription_id', 'c.local_user_id', 'c.period_days', 'c.day_zone_from', 's.uuid', 's.canceled_at'])
            ->chunkById(100, function ($rows) use (&$out, $now): void {
                foreach ($rows as $row) {
                    $found = $this->check($row, $now);

                    if ($found !== null) {
                        $out[] = $found;
                    }
                }
            }, 'c.id', 'id');

        $order = [self::REFUSED => 0, self::CANCELED => 1, self::POSSIBLE => 2];
        usort($out, static fn (array $a, array $b): int => $order[$a['why']] <=> $order[$b['why']]);

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function check(object $row, string $now): ?array
    {
        $state = $this->window->state((string) $row->uuid, null, false);

        if (($state['closes_at'] ?? null) === null) {
            return null;
        }

        $before = Time::addDays($state['concluded_at'], (int) $row->period_days);
        $refusedAt = DB::table(History::TABLE)->where('subscription_id', $row->subscription_id)->where('kind', History::WITHDRAWAL_LATE)
            ->orderBy('at')->value('at');
        $within = static fn (?string $at): bool => $at !== null && strcmp($at, $before) >= 0 && strcmp($at, $state['closes_at']) < 0;
        $why = match (true) {
            $refusedAt !== null && strcmp((string) $refusedAt, $state['closes_at']) < 0 => self::REFUSED,
            // Recorded since this rule: refused only when the history says so.
            $row->day_zone_from === Consents::RECORDED || strcmp($now, $before) < 0 || strcmp($before, $state['closes_at']) >= 0 => null,
            $within(Time::canonical($row->canceled_at)) => self::CANCELED,
            default => self::POSSIBLE,
        };

        if ($why === null || DB::table(History::TABLE)->where('subscription_id', $row->subscription_id)->where('kind', History::WITHDRAWAL)->exists()
            || DB::table(Refunds::TABLE)->where('subscription_id', $row->subscription_id)->where('kind', Refunds::WITHDRAWAL)->exists()
            || ($this->requests)()->findByKey(RefundEvents::SOURCE, Refunds::withdrawalKey((string) $row->uuid)) !== null) {
            return null;
        }

        return ['subscription_id' => (string) $row->uuid, 'user_id' => (string) $row->local_user_id, 'why' => $why,
            'at' => match ($why) {
                self::REFUSED => (string) $refusedAt,
                self::CANCELED => (string) $row->canceled_at,
                default => null,
            }, 'counted_before' => $before, 'closes_at' => $state['closes_at'], 'zone' => $state['zone']];
    }
}

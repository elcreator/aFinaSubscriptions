<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Carbon\Carbon;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use EvolutionCMS\Support\SiteTimezone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Withdrawal consents, one per subscription (afsub_consents): the mode (service or content), when, which text
 * version, which withdrawal period applied then, and the order of the first paid period once it exists. A refund
 * reads the period from here, not from today's config. Only what proves the consent is kept, and only for
 * `withdrawal.retention_years` after the subscription ended (purge()).
 *
 * Legal basis (docs/legal-basis.md): LB-SK-CONSUMER-17-10; service mode LB-EU-CRD-14-3, LB-SK-CONSUMER-21-5;
 * content mode LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M; the confirmation LB-SK-CONSUMER-17-12-B; retention
 * LB-SK-CIVIL-101, LB-EU-GDPR-5-1-CE.
 */
final class Consents
{
    public const TABLE = 'afsub_consents';

    /**
     * Fired once the first period of a subscription is accepted, i.e. when access starts, until every listener took
     * it: the data of the confirmation the consumer must get on a durable medium (LB-SK-CONSUMER-17-12-B). Payload:
     * see confirmation().
     */
    public const RECORDED_EVENT = 'aFinaSubscriptions.ConsentRecorded';

    /** How long a claim holds a confirmation; a process that stopped after its claim is retried after it. */
    public const LEASE_MINUTES = 10;
    /** The back-off after a failed attempt doubles from a minute up to this. */
    public const MAX_BACKOFF_MINUTES = 60;
    public const NO_LISTENER = 'no_listener';

    /** `day_zone_from`: the zone was the site's when the consent was given; older rows hold `assumed`. */
    public const RECORDED = 'recorded';

    public function __construct(private Clock $clock)
    {
    }

    public function record(object $subscription, WithdrawalConsent $consent, int $periodDays, string $mode, ?string $buyerCountry = null): void
    {
        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore([
            'subscription_id' => $subscription->id,
            'environment' => $subscription->environment,
            'local_user_id' => $subscription->local_user_id,
            'plan_code' => (string) $subscription->plan_code,
            'mode' => $mode,
            'text_version' => substr($consent->textVersion, 0, 32),
            'period_days' => $periodDays,
            'accepted_at' => $consent->acceptedAt,
            'day_zone' => self::siteZone(),
            'day_zone_from' => self::RECORDED,
            'buyer_country' => $buyerCountry,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** The website's time zone, an IANA name. */
    public static function siteZone(): string
    {
        return SiteTimezone::resolve(function_exists('evo') ? evo()->getConfig('site_timezone') : null);
    }

    /** The buyer's country of a later form of the same open checkout; an unknown one keeps the country known before. */
    public function buyer(int $subscriptionId, ?string $country): void
    {
        if ($country !== null) {
            DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->update(['buyer_country' => $country, 'updated_at' => Carbon::now()]);
        }
    }

    /**
     * Keeps the later of the end kept and the one counted now, so what the customer was shown is never made shorter.
     *
     * @param int|null $kept the end as read with the consent, seconds since 1970 UTC
     */
    public function keepEnd(int $subscriptionId, ?int $kept, int $ends): int
    {
        if ($kept !== null && $kept >= $ends) {
            return $kept;
        }

        $won = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)
            ->where(static fn ($q) => $q->whereNull('withdrawal_ends_ts')->orWhere('withdrawal_ends_ts', '<', $ends))->update(['withdrawal_ends_ts' => $ends]);

        if ($won > 0) {
            return $ends;
        }

        // Another request kept a later end meanwhile. A locking read: a transaction's snapshot may predate it.
        return max($ends, (int) DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->lockForUpdate()->value('withdrawal_ends_ts'));
    }

    /**
     * @return array{mode: string, accepted_at: string, text_version: string, period_days: int, order_source: ?string, order_id: ?string,
     *     day_zone: ?string, day_zone_from: ?string, buyer_country: ?string, withdrawal_ends_ts: ?int}|null
     */
    public function forSubscription(int $subscriptionId): ?array
    {
        $row = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->first();

        return $row === null ? null : [
            'mode' => (string) $row->mode,
            'accepted_at' => (string) $row->accepted_at,
            'text_version' => (string) $row->text_version,
            'period_days' => (int) $row->period_days,
            'order_source' => $row->order_source === null ? null : (string) $row->order_source,
            'order_id' => $row->order_id === null ? null : (string) $row->order_id,
            'day_zone' => $row->day_zone,
            'day_zone_from' => $row->day_zone_from,
            'buyer_country' => $row->buyer_country,
            'withdrawal_ends_ts' => $row->withdrawal_ends_ts === null ? null : (int) $row->withdrawal_ends_ts,
        ];
    }

    /** Links the consent to the order of the first period recorded; later periods leave it as it is. */
    public function linkOrder(int $subscriptionId, string $orderSource, string $orderId): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->whereNull('order_id')
            ->update(['order_source' => $orderSource, 'order_id' => $orderId, 'updated_at' => Carbon::now()]);
    }

    /**
     * What a confirmation on a durable medium needs: the consent text (as a translation key of this package with
     * its replacements, and the version the customer saw), its time, the mode, the withdrawal period and the
     * order. No personal data beyond the opaque user id.
     *
     * @return array<string, mixed>|null
     */
    public function confirmation(int $subscriptionId): ?array
    {
        $row = DB::table(self::TABLE . ' as c')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'c.subscription_id')
            ->where('c.subscription_id', $subscriptionId)->first(['c.*', 's.uuid']);

        return $row === null ? null : [
            'subscription_id' => (string) $row->uuid,
            'environment' => (string) $row->environment,
            'local_user_id' => (string) $row->local_user_id,
            'plan_code' => (string) $row->plan_code,
            'mode' => (string) $row->mode,
            'text_key' => 'aFinaSubscriptions::global.withdrawal_text_' . $row->mode,
            'text_replace' => ['days' => (int) $row->period_days],
            'text_version' => (string) $row->text_version,
            'accepted_at' => (string) $row->accepted_at,
            'period_days' => (int) $row->period_days,
            'order_source' => $row->order_source,
            'order_id' => $row->order_id,
        ];
    }

    /**
     * Makes the confirmation of a subscription's consent due: the outbox row, written in the transaction that accepts
     * the first period, so it can neither get lost nor be sent for a period that rolled back.
     */
    public function due(int $subscriptionId): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->whereNull('announce_due_at')
            ->update(['announce_due_at' => $this->clock->now(), 'updated_at' => Carbon::now()]);
    }

    /**
     * Hands due confirmations to the listeners of RECORDED_EVENT: after the state transaction committed, and again
     * from the tick. Each is claimed with a lease first, so two processes never send it together and one that
     * stopped after its claim is retried once the lease ran out. A confirmation waits until the consent is linked to
     * the order of the initial (`create`) period, so it never goes out without that order. It counts as announced only when every listener
     * returned; a failing listener leaves it pending with the error and a back-off. Delivery is at least once:
     * listeners tell repeats apart by `subscription_id`. Without any listener nothing is sent and no attempt counts.
     *
     * @return int confirmations announced
     */
    public function announce(?int $subscriptionId = null, int $limit = 100): int
    {
        if (DB::transactionLevel() > 0) {
            return 0; // inside someone's transaction the period may still roll back: the tick announces it
        }

        $now = $this->clock->now();
        $rows = $this->claimable($now)->when($subscriptionId !== null, static fn ($q) => $q->where('subscription_id', $subscriptionId))
            ->orderBy('announce_due_at')->orderBy('id')->limit($limit)->get(['id', 'subscription_id', 'announce_attempts']);

        if ($rows->isEmpty()) {
            return 0;
        }

        if (!SoftEvents::hasListeners(self::RECORDED_EVENT)) {
            DB::table(self::TABLE)->whereIn('id', $rows->pluck('id')->all())->update(['announce_error' => self::NO_LISTENER, 'updated_at' => Carbon::now()]);

            return 0;
        }

        $count = 0;

        foreach ($rows as $row) {
            $attempt = (int) $row->announce_attempts + 1;
            $claimed = $this->claimable($now)->where('id', $row->id)->where('announce_attempts', $row->announce_attempts)
                ->update(['announce_attempts' => $attempt, 'announce_lease_until' => Time::addMinutes($now, self::LEASE_MINUTES), 'updated_at' => Carbon::now()]);

            if ($claimed === 1 && $this->deliver($row, $attempt)) {
                $count++;
            }
        }

        return $count;
    }

    /** Confirmations due and not announced yet, whether they wait for a listener, a lease or a retry. */
    public function unannounced(): int
    {
        return DB::table(self::TABLE)->whereNotNull('announce_due_at')->whereNull('announced_at')->count();
    }

    private function deliver(object $row, int $attempt): bool
    {
        $payload = $this->confirmation((int) $row->subscription_id);

        if ($payload === null) {
            return false;
        }

        $results = SoftEvents::collect(self::RECORDED_EVENT, $payload);
        $failed = array_values(array_filter($results, static fn (array $r) => !$r['ok']));
        $now = $this->clock->now();

        if ($results !== [] && $failed === []) {
            DB::table(self::TABLE)->where('id', $row->id)->whereNull('announced_at')
                ->update(['announced_at' => $now, 'announce_lease_until' => null, 'announce_error' => null, 'updated_at' => Carbon::now()]);

            return true;
        }

        // Only the exception class is kept: a message may carry personal data.
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'announce_lease_until' => Time::addMinutes($now, min(self::MAX_BACKOFF_MINUTES, 2 ** min($attempt - 1, 10))),
            'announce_error' => substr($failed === [] ? self::NO_LISTENER : (string) $failed[0]['exception'], 0, 191),
            'updated_at' => Carbon::now(),
        ]);

        return false;
    }

    private function claimable(string $now): Builder
    {
        // Never without the initial period's order: a renewal accepted first makes it due, the create order releases it.
        return DB::table(self::TABLE)->whereNotNull('announce_due_at')->whereNull('announced_at')->whereNotNull('order_id')
            ->where(static fn ($q) => $q->whereNull('announce_lease_until')->orWhere('announce_lease_until', '<=', $now));
    }

    /**
     * Deletes consent evidence past its retention: of subscriptions ended before $before, and of checkouts never
     * concluded whose consent is older than $before.
     */
    public function purge(string $before, int $limit = 100): int
    {
        $ids = DB::table(self::TABLE . ' as c')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'c.subscription_id')
            ->where(static function ($q) use ($before) {
                $q->where(static fn ($e) => $e->whereNotNull('s.ended_at')->where('s.ended_at', '<', $before))
                    ->orWhere(static fn ($n) => $n->whereNull('s.subscription_ref')->where('s.paid_periods', 0)->where('c.accepted_at', '<', $before));
            })->orderBy('c.id')->limit($limit)->pluck('c.id');

        return $ids->isEmpty() ? 0 : DB::table(self::TABLE)->whereIn('id', $ids->all())->delete();
    }
}

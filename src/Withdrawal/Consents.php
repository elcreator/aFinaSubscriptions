<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Carbon\Carbon;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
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
     * Fired once the first period of a subscription is accepted, i.e. when access starts: the data of the
     * confirmation the consumer must get on a durable medium (LB-SK-CONSUMER-17-12-B). Payload: see confirmation().
     */
    public const RECORDED_EVENT = 'aFinaSubscriptions.ConsentRecorded';

    public function record(object $subscription, WithdrawalConsent $consent, int $periodDays, string $mode): void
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
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return array{mode: string, accepted_at: string, text_version: string, period_days: int, order_source: ?string, order_id: ?string}|null */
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
     * Fires RECORDED_EVENT for consents whose subscription has an accepted period and that were not announced yet,
     * then marks them. Runs after the state transaction committed (and from the tick), so a rolled back period
     * never sends a confirmation. A listener that fails is skipped by the kernel; the consent stays announced.
     */
    public function announce(?int $subscriptionId = null, int $limit = 100): int
    {
        if (DB::transactionLevel() > 0) {
            return 0; // inside someone's transaction the period may still roll back: the tick announces it
        }

        $ids = DB::table(self::TABLE . ' as c')->join(SubscriptionStore::TABLE . ' as s', 's.id', '=', 'c.subscription_id')
            ->whereNull('c.announced_at')->where('s.paid_periods', '>', 0)
            ->when($subscriptionId !== null, static fn ($q) => $q->where('c.subscription_id', $subscriptionId))
            ->orderBy('c.id')->limit($limit)->pluck('c.subscription_id');
        $count = 0;

        foreach ($ids as $id) {
            // Claim first: two processes never both announce one consent.
            $claimed = DB::table(self::TABLE)->where('subscription_id', $id)->whereNull('announced_at')
                ->update(['announced_at' => Carbon::now()->format('Y-m-d\TH:i:s.v\Z'), 'updated_at' => Carbon::now()]);

            if ($claimed === 1 && ($payload = $this->confirmation((int) $id)) !== null) {
                SoftEvents::fire(self::RECORDED_EVENT, $payload);
                $count++;
            }
        }

        return $count;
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

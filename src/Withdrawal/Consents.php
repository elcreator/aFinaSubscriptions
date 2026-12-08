<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Withdrawal waivers, one per subscription (afsub_consents): when, which text version, which withdrawal period
 * applied then, and the order of the first paid period once it exists. A refund policy reads the period from here,
 * not from today's config. Legal basis: LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M (docs/legal-basis.md).
 */
final class Consents
{
    public const TABLE = 'afsub_consents';

    public function record(object $subscription, WithdrawalConsent $consent, int $periodDays): void
    {
        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore([
            'subscription_id' => $subscription->id,
            'environment' => $subscription->environment,
            'local_user_id' => $subscription->local_user_id,
            'plan_code' => (string) $subscription->plan_code,
            'text_version' => substr($consent->textVersion, 0, 32),
            'period_days' => $periodDays,
            'accepted_at' => $consent->acceptedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return array{accepted_at: string, text_version: string, period_days: int, order_source: ?string, order_id: ?string}|null */
    public function forSubscription(int $subscriptionId): ?array
    {
        $row = DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->first();

        return $row === null ? null : [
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
}

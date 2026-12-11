<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFinaSubscriptions\Support\Time;
use Illuminate\Support\Facades\DB;

/**
 * Open checkouts (afsub_checkouts): at most one per member and environment, so two forms never open two
 * provider sessions. A checkout is open until it expires (the later of `checkout.ttl_minutes` and the provider
 * session's expiry) or the provider links its subscription. Locked after the member row.
 */
final class Checkouts
{
    public const TABLE = 'afsub_checkouts';

    /** How long a provider checkout call may still answer: after that a call never answered is taken as dead. */
    public const CALL_MINUTES = 60;

    /** Locks the member's checkout row, creating it first. */
    public function lock(string $environment, string $userId): object
    {
        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore(['environment' => $environment, 'local_user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table(self::TABLE)->where('environment', $environment)->where('local_user_id', $userId)->lockForUpdate()->first();
    }

    /** The subscription id of the open checkout in a locked row, or null when none is open at $now. */
    public static function open(object $checkout, string $now): ?int
    {
        if ($checkout->subscription_id === null || ($checkout->expires_at !== null && strcmp($now, (string) $checkout->expires_at) >= 0)) {
            return null;
        }

        return (int) $checkout->subscription_id;
    }

    public function start(object $checkout, int $subscriptionId, string $planCode, string $expiresAt): void
    {
        DB::table(self::TABLE)->where('id', $checkout->id)->update(['subscription_id' => $subscriptionId, 'plan_code' => $planCode,
            'expires_at' => $expiresAt, 'updated_at' => Carbon::now()]);
    }

    /**
     * Moves the expiry of an open checkout later, to the provider session's own: until that session expires it can
     * still be paid, so no second one opens. The kernel has no call to expire a session early.
     */
    public function extendTo(int $subscriptionId, string $expiresAt): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->where('expires_at', '<', $expiresAt)
            ->update(['expires_at' => $expiresAt, 'updated_at' => Carbon::now()]);
    }

    /**
     * Marks the provider checkout call of a subscription as in flight, in the transaction that opened the checkout: until
     * it answers, the provider may still open a session that outlives the checkout's expiry.
     */
    public function calling(object $row, string $now): object
    {
        DB::table(SubscriptionStore::TABLE)->where('id', $row->id)->update(['checkout_call_at' => $now]);

        return $row;
    }

    /** Clears the mark of the call that set it, once its answer settled what the session can still do. */
    public function answered(int $subscriptionId, string $calledAt): void
    {
        DB::table(SubscriptionStore::TABLE)->where('id', $subscriptionId)->where('checkout_call_at', $calledAt)->update(['checkout_call_at' => null]);
    }

    /** Whether a checkout call of the subscription row may still answer at $now. */
    public static function callInFlight(object $row, string $now): bool
    {
        return $row->checkout_call_at !== null && strcmp($now, Time::addMinutes((string) $row->checkout_call_at, self::CALL_MINUTES)) < 0;
    }

    /** Closes the checkout of a subscription the provider linked. */
    public function release(int $subscriptionId): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)
            ->update(['subscription_id' => null, 'plan_code' => null, 'expires_at' => null, 'updated_at' => Carbon::now()]);
    }
}

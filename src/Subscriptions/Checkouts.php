<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Open checkouts (afsub_checkouts): at most one per member and environment, so two forms never open two
 * provider sessions. A checkout is open until it expires (the later of `checkout.ttl_minutes` and the provider
 * session's expiry), the provider links its subscription or the session is expired at the provider. Locked after the
 * member row.
 *
 * All checkout calls of one subscription share its provider idempotency key, so they concern at most one provider
 * session. A call stays recorded (and the subscription unerasable) until an answer settles that session: an expiry or a
 * refusal. A call whose answer was lost stays until the provider links the subscription or the session is expired.
 */
final class Checkouts
{
    public const TABLE = 'afsub_checkouts';

    /** Provider checkout calls not settled yet: one row per call, deleted once that call's answer settled the session. */
    public const CALLS = 'afsub_checkout_calls';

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
     * still be paid, so no second one opens (unless the session is expired at the provider first, expired()).
     */
    public function extendTo(int $subscriptionId, string $expiresAt): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->where('expires_at', '<', $expiresAt)
            ->update(['expires_at' => $expiresAt, 'updated_at' => Carbon::now()]);
    }

    /** Records a provider checkout call of a subscription, in the transaction that opened or reused its checkout. */
    public function calling(int $subscriptionId, string $now): int
    {
        return (int) DB::table(self::CALLS)->insertGetId(['subscription_id' => $subscriptionId, 'called_at' => $now]);
    }

    /**
     * Records a call's answer. One that settled the session (its expiry, or a refusal) removes the call and the calls
     * that already answered without settling it; a call still waiting for its answer stays. Any other answer only marks
     * its own call answered. The provider's session ref is kept, so the session can be expired later.
     */
    public function answered(int $subscriptionId, int $callId, bool $settled, ?string $checkoutRef, string $now): void
    {
        if ($checkoutRef !== null && $checkoutRef !== '') {
            DB::table(SubscriptionStore::TABLE)->where('id', $subscriptionId)->update(['checkout_ref' => substr($checkoutRef, 0, 191)]);
        }

        if (!$settled) {
            DB::table(self::CALLS)->where('id', $callId)->update(['answered_at' => $now]);

            return;
        }

        DB::table(self::CALLS)->where('subscription_id', $subscriptionId)
            ->where(static fn ($q) => $q->where('id', $callId)->orWhereNotNull('answered_at'))->delete();
    }

    /** Whether a checkout call of the subscription is not settled yet. */
    public static function unsettled(int $subscriptionId): bool
    {
        return DB::table(self::CALLS)->where('subscription_id', $subscriptionId)->exists();
    }

    /**
     * The provider expired the subscription's session: nothing can pay it any more, whatever its calls still answer (a
     * known ref means the one provider call of its key returned), so its calls and its open checkout end.
     */
    public function expired(int $subscriptionId): void
    {
        // The checkout row first: it waits for a checkout that is reusing this session right now to record its call.
        $this->release($subscriptionId);
        DB::table(self::CALLS)->where('subscription_id', $subscriptionId)->delete();
    }

    /** Closes the checkout of a subscription the provider linked. */
    public function release(int $subscriptionId): void
    {
        DB::table(self::TABLE)->where('subscription_id', $subscriptionId)
            ->update(['subscription_id' => null, 'plan_code' => null, 'expires_at' => null, 'updated_at' => Carbon::now()]);
    }
}

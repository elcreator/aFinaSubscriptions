<?php

namespace Elcreator\aFinaSubscriptions\State;

use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;

/**
 * The local status of a subscription, from the facts and the clock. Pure: the same facts at the same time give
 * the same status, so a repeated or late event, or a tick that runs twice, changes nothing.
 *
 * | provider  | other facts                                   | status                          |
 * |-----------|-----------------------------------------------|---------------------------------|
 * | none      |                                               | incomplete                      |
 * | incomplete|                                               | incomplete                      |
 * | active    | no paid period                                | incomplete (access after payment) |
 * | active    | paid, cancel at period end, before the end    | canceled, until the period end  |
 * | active    | paid, cancel at period end, end passed        | ended at the period end         |
 * | active    | paid                                          | active                          |
 * | past_due  | paid, before grace_until                      | past_due, until grace_until     |
 * | past_due  | paid, grace_until passed                      | ended at grace_until            |
 * | canceled  | paid, was past due, before grace_until        | grace, until grace_until        |
 * | canceled  | otherwise                                     | ended when the provider ended it |
 *
 * Anything unknown (an unknown provider status, past due without a paid period, a missing grace window) gives
 * no access.
 */
final class StateMachine
{
    public static function derive(Facts $facts, string $now): Derived
    {
        $ended = static fn (?string $at) => new Derived(Status::ENDED, null, $at ?? $facts->canceledAt ?? $facts->observedAt);

        switch ($facts->providerStatus) {
            case SubscriptionContract::ACTIVE:
                if (!$facts->paid) {
                    return new Derived(Status::INCOMPLETE);
                }

                if (!$facts->cancelAtPeriodEnd) {
                    return new Derived(Status::ACTIVE);
                }

                if ($facts->currentPeriodEnd === null) {
                    // The provider names no end: access stays until it reports the subscription canceled.
                    return new Derived(Status::CANCELED);
                }

                return strcmp($now, $facts->currentPeriodEnd) >= 0 ? $ended($facts->currentPeriodEnd)
                    : new Derived(Status::CANCELED, $facts->currentPeriodEnd);

            case SubscriptionContract::PAST_DUE:
                if (!$facts->paid || $facts->graceUntil === null) {
                    return $facts->paid ? $ended(null) : new Derived(Status::INCOMPLETE);
                }

                return strcmp($now, $facts->graceUntil) >= 0 ? $ended($facts->graceUntil) : new Derived(Status::PAST_DUE, $facts->graceUntil);

            case SubscriptionContract::CANCELED:
                if ($facts->paid && $facts->pastDueSince !== null && $facts->graceUntil !== null && strcmp($now, $facts->graceUntil) < 0) {
                    return new Derived(Status::GRACE, $facts->graceUntil);
                }

                if ($facts->paid && $facts->pastDueSince !== null && $facts->graceUntil !== null) {
                    // Access was kept until the grace window closed, whenever the provider ended billing.
                    return $ended($facts->graceUntil);
                }

                return $ended(null);

            default:
                return new Derived(Status::INCOMPLETE);
        }
    }
}

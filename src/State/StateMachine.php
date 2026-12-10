<?php

namespace Elcreator\aFinaSubscriptions\State;

use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\Support\Time;

/**
 * The local status of a subscription, from the facts and the clock. Pure: the same facts at the same time give
 * the same status, so a repeated or late event, or a tick that runs twice, changes nothing.
 *
 * | provider  | other facts                                   | status                          |
 * |-----------|-----------------------------------------------|---------------------------------|
 * | none      |                                               | incomplete                      |
 * | incomplete|                                               | incomplete                      |
 * | active    | no accepted period                            | incomplete (access after payment) |
 * | active    | paid through passed                           | ended when the paid access ended |
 * | active    | paid, cancel at period end, before the end    | canceled, until the period end  |
 * | active    | paid, cancel at period end, end passed        | ended at the period end         |
 * | active    | paid                                          | active, until paid through      |
 * | past_due  | paid, before grace_until                      | past_due, until grace_until     |
 * | past_due  | paid, grace_until passed                      | ended at grace_until            |
 * | canceled  | paid, was past due, before grace_until        | grace, until grace_until        |
 * | canceled  | otherwise                                     | ended when the provider ended it |
 * | any       | revoked by a refund or a withdrawal           | ended when revoked              |
 *
 * Anything unknown (an unknown provider status, past due without a paid period, a missing grace window) gives
 * no access. A provider that reports a subscription active does not by itself pay for it: access lasts as long
 * as accepted periods do (Facts::$paidThrough).
 */
final class StateMachine
{
    public static function derive(Facts $facts, string $now): Derived
    {
        $ended = static fn (?string $at) => new Derived(Status::ENDED, null, $at ?? $facts->canceledAt ?? $facts->observedAt);

        // A refund or a withdrawal ended access: no later provider state gives it back.
        if ($facts->revokedAt !== null) {
            return $ended($facts->revokedAt);
        }

        switch ($facts->providerStatus) {
            case SubscriptionContract::ACTIVE:
                if (!$facts->paid) {
                    return new Derived(Status::INCOMPLETE);
                }

                $paid = $facts->paidThrough;

                if (!$facts->cancelAtPeriodEnd) {
                    return $paid !== null && strcmp($now, $paid) >= 0 ? $ended($paid) : new Derived(Status::ACTIVE, $paid);
                }

                // Access ends at the period end, or earlier when no accepted period pays for it.
                $end = Time::earliest($facts->currentPeriodEnd, $paid);

                if ($end === null) {
                    // Neither names an end: access stays until the provider reports the subscription canceled.
                    return new Derived(Status::CANCELED);
                }

                return strcmp($now, $end) >= 0 ? $ended($end) : new Derived(Status::CANCELED, $end);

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

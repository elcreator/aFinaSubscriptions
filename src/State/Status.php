<?php

namespace Elcreator\aFinaSubscriptions\State;

/** Local subscription statuses: what the subscriber may access, not only what the provider bills. */
final class Status
{
    /** Opened, nothing paid yet (or the first payment failed): no access. */
    public const INCOMPLETE = 'incomplete';
    /** Reserved for trials; the K48 contract reports a provider trial as active, so it is never derived yet. */
    public const TRIALING = 'trialing';
    /** Paid and billing: access. */
    public const ACTIVE = 'active';
    /** A renewal failed and the provider still retries; access until the grace period ends. */
    public const PAST_DUE = 'past_due';
    /** The provider ended the subscription after failed renewals; access until the site's grace period ends. */
    public const GRACE = 'grace';
    /** A cancel at the period end is scheduled; access until that end. */
    public const CANCELED = 'canceled';
    /** No access. Changes only when the provider reports a newer state. */
    public const ENDED = 'ended';

    public const ALL = [self::INCOMPLETE, self::TRIALING, self::ACTIVE, self::PAST_DUE, self::GRACE, self::CANCELED, self::ENDED];

    /** Statuses that give the plan's level. */
    public const ACCESS = [self::TRIALING, self::ACTIVE, self::PAST_DUE, self::GRACE, self::CANCELED];

    /** Statuses with a payment problem the subscriber should fix. */
    public const DUNNING = [self::PAST_DUE, self::GRACE];

    public static function grantsAccess(string $status): bool
    {
        return in_array($status, self::ACCESS, true);
    }
}

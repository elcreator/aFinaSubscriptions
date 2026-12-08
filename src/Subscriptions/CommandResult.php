<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

/**
 * What a command asked of the provider and how it answered: `confirmed` (the state follows as an event at once),
 * `pending` (accepted; the state follows by notification) or `unknown` (no answer; a repeat with the same request
 * asks again and never sends twice). The local state changes only when the provider's state arrives.
 */
final readonly class CommandResult
{
    public const CHECKOUT = 'checkout';
    public const CHANGE_NOW = 'change_now';
    public const CHANGE_AT_PERIOD_END = 'change_at_period_end';
    public const DROP_SCHEDULED_CHANGE = 'drop_scheduled_change';
    public const CANCEL_AT_PERIOD_END = 'cancel_at_period_end';
    public const CANCEL_NOW = 'cancel_now';
    public const RESUME = 'resume';

    public function __construct(
        public string $action,
        public string $outcome,
        public string $subscriptionId,
        public ?string $redirectUrl = null,
    ) {
    }
}

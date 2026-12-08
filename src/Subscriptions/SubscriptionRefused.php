<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

/**
 * A subscription command refused before anything was charged or changed. $refusal is stable and safe to show; the
 * message key is `aFinaSubscriptions::global.refused_<code>`. $providerCode is the provider's own safe code of a
 * rejected change, e.g. `card_declined`.
 */
final class SubscriptionRefused extends \RuntimeException
{
    public function __construct(public readonly string $refusal, public readonly ?string $providerCode = null)
    {
        parent::__construct('Subscription command refused: ' . $refusal . ($providerCode === null ? '' : " ({$providerCode})") . '.');
    }

    public function messageKey(): string
    {
        return 'aFinaSubscriptions::global.refused_' . $this->refusal;
    }
}

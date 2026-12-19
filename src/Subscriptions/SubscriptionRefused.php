<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

/**
 * A subscription command refused before anything was charged or changed. $refusal is stable and safe to show; the
 * message key is `aFinaSubscriptions::global.refused_<code>`. $providerCode is the provider's own safe code of a
 * rejected change, e.g. `card_declined`. $missing names the address fields of an `address_required` refusal (country,
 * street, city, postcode); their message keys are `aFinaSubscriptions::global.address_missing_<field>`.
 */
final class SubscriptionRefused extends \RuntimeException
{
    /** @param list<string> $missing */
    public function __construct(public readonly string $refusal, public readonly ?string $providerCode = null, public readonly array $missing = [])
    {
        parent::__construct('Subscription command refused: ' . $refusal . ($providerCode === null ? '' : " ({$providerCode})")
            . ($missing === [] ? '' : ' (missing: ' . implode(', ', $missing) . ')') . '.');
    }

    public function messageKey(): string
    {
        return 'aFinaSubscriptions::global.refused_' . $this->refusal;
    }

    /** @return array<string, string> message key by missing address field */
    public function missingMessageKeys(): array
    {
        return array_combine($this->missing, array_map(static fn (string $field): string => 'aFinaSubscriptions::global.address_missing_' . $field, $this->missing));
    }
}

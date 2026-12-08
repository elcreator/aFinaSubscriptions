<?php

namespace Elcreator\aFinaSubscriptions\Withdrawal;

/**
 * What the checkout form reports: whether the customer ticked the box agreeing to immediate access to digital
 * content and to losing the right of withdrawal, the version of the text they saw, and when they ticked it
 * (the request time, as an RFC 3339 UTC time with milliseconds). Legal basis: LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M.
 */
final readonly class WithdrawalConsent
{
    public function __construct(public bool $accepted, public string $textVersion, public string $acceptedAt)
    {
    }
}

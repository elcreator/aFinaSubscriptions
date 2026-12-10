<?php

namespace Elcreator\aFinaSubscriptions\State;

/**
 * What the local status is derived from: the newest provider state applied (by kernel revision), whether a
 * period was paid and accepted, until when accepted periods pay for access, and the grace window, all as
 * provider times.
 *
 * $paidThrough is the end of the contiguous accepted periods from the provider's current period on (stopping at the
 * first gap), plus the renewal wait unless a period from that end on arrived and was not accepted; null when no
 * accepted period names an end.
 *
 * $revokedAt is set when a refund or a withdrawal ended access here: the subscription stays ended from then on.
 */
final readonly class Facts
{
    public function __construct(
        public ?string $providerStatus,
        public bool $paid,
        public bool $cancelAtPeriodEnd = false,
        public ?string $currentPeriodEnd = null,
        public ?string $canceledAt = null,
        public ?string $observedAt = null,
        public ?string $pastDueSince = null,
        public ?string $graceUntil = null,
        public ?string $paidThrough = null,
        public ?string $revokedAt = null,
    ) {
    }
}

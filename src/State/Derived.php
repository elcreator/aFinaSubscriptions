<?php

namespace Elcreator\aFinaSubscriptions\State;

/**
 * A derived status: $deadline is when it changes by time alone (the tick re-derives then); $endedAt is the
 * provider time access ended at, for an ended status.
 */
final readonly class Derived
{
    public function __construct(public string $status, public ?string $deadline = null, public ?string $endedAt = null)
    {
    }
}

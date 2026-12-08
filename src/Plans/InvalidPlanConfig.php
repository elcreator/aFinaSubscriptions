<?php

namespace Elcreator\aFinaSubscriptions\Plans;

/** The levels or plans in config are not usable; every problem is listed, keyed by its config path. */
final class InvalidPlanConfig extends \RuntimeException
{
    /** @param array<string, string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('CONFIG_INVALID: ' . implode('; ', array_map(static fn ($k, $v) => "$k $v", array_keys($problems), $problems)) . '.');
    }
}

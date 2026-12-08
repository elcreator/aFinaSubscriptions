<?php

namespace Elcreator\aFinaSubscriptions\Plans;

use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;

/**
 * Provider prices of plans. An aFina mapping of domain `plan_price` (key: the plan code) on the connection and
 * environment wins; else the plan's `price_refs` for the environment. Exact keys only: a wildcard mapping would
 * bill every plan at one price.
 *
 * The way back, from a price the provider reports to a plan, checks every plan: a price no plan has, or one that
 * two plans share, names no plan.
 */
final class PriceRefs
{
    public const DOMAIN = 'plan_price';

    /** @param \Closure(): ?MappingRepository $mappings */
    public function __construct(private PlanCatalog $plans, private \Closure $mappings)
    {
    }

    public function priceOf(Plan $plan, string $connectionId, string $environment): ?string
    {
        $mapped = $this->mapped($plan->code, $connectionId, $environment);

        if ($mapped !== null) {
            return $mapped;
        }

        $ref = $plan->priceRefs[$environment] ?? null;

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    public function planFor(string $priceRef, string $connectionId, string $environment): ?Plan
    {
        if ($priceRef === '') {
            return null;
        }

        $found = [];

        foreach ($this->plans->all() as $plan) {
            if ($this->priceOf($plan, $connectionId, $environment) === $priceRef) {
                $found[] = $plan;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    private function mapped(string $code, string $connectionId, string $environment): ?string
    {
        // A failing lookup throws: guessing the config price could bill another price than the one mapped.
        $value = ($this->mappings)()?->getExact(new MappingQuery(self::DOMAIN, $code, $connectionId, $environment));

        if ($value === null || $value->tombstone) {
            return null;
        }

        $ref = $value->value;

        return is_string($ref) && $ref !== '' && strlen($ref) <= 191 ? $ref : null;
    }
}

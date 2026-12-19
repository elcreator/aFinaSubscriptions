<?php

namespace Elcreator\aFinaSubscriptions\Plans;

use Elcreator\aFina\Events\CurrencyTable;

/**
 * The plans and levels a site configured. Levels are an ordered list of the site's own codes, lowest first; no code
 * is built in. Built only from a valid config: every problem is reported at once (InvalidPlanConfig).
 */
final class PlanCatalog
{
    public const CODE = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D';
    public const MAX_ALLOWANCE = 1000;

    /** @var array<string, int> level code => rank from 1 */
    private array $ranks = [];

    /** @param array<string, Plan> $plans */
    private function __construct(array $levels, private array $plans)
    {
        foreach (array_values($levels) as $i => $level) {
            $this->ranks[$level] = $i + 1;
        }
    }

    /**
     * @param array<mixed> $levels
     * @param array<mixed> $plans
     * @throws InvalidPlanConfig
     */
    public static function fromConfig(array $levels, array $plans): self
    {
        $problems = [];

        if (!array_is_list($levels)) {
            $problems['levels'] = 'must be a list of level codes, lowest first';
            $levels = array_values($levels);
        }

        foreach ($levels as $i => $level) {
            if (!is_string($level) || !preg_match(self::CODE, $level)) {
                $problems["levels.$i"] = 'must be a lowercase code';
            } elseif (array_search($level, $levels, true) !== $i) {
                $problems["levels.$i"] = 'repeats a level';
            }
        }

        $built = [];

        foreach ($plans as $code => $plan) {
            $at = "plans.$code";

            if (!is_string($code) || !preg_match(self::CODE, $code)) {
                $problems[$at] = 'needs a lowercase code as its key';

                continue;
            }

            if (!is_array($plan)) {
                $problems[$at] = 'must be an array';

                continue;
            }

            $before = count($problems);
            $level = $plan['level'] ?? null;
            $interval = $plan['interval'] ?? null;
            $amount = $plan['amount_minor'] ?? null;
            $currency = $plan['currency'] ?? null;
            $sku = $plan['sku'] ?? null;
            $title = $plan['title'] ?? $code;
            $productId = $plan['product_id'] ?? 0;
            $refs = $plan['price_refs'] ?? [];
            $allowances = $plan['allowances'] ?? [];
            $electronic = $plan['electronic'] ?? true;

            if (!is_string($level) || !in_array($level, $levels, true)) {
                $problems["$at.level"] = 'must be one of the configured levels';
            }

            if (!in_array($interval, Plan::INTERVALS, true)) {
                $problems["$at.interval"] = 'must be month or year';
            }

            if (!is_int($amount) || $amount < 0) {
                $problems["$at.amount_minor"] = 'must be a non-negative integer of minor units';
            }

            if (!is_string($currency) || CurrencyTable::exponent($currency) === null) {
                $problems["$at.currency"] = 'must be an ISO 4217 code';
            }

            if (!is_string($sku) || trim($sku) === '' || strlen($sku) > 64) {
                $problems["$at.sku"] = 'must be a SKU of 1 to 64 characters';
            }

            if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 191) {
                $problems["$at.title"] = 'must be a text of 1 to 191 characters';
            }

            if (!is_int($productId) || $productId < 0) {
                $problems["$at.product_id"] = 'must be a non-negative integer';
            }

            if (!is_bool($electronic)) {
                $problems["$at.electronic"] = 'must be true or false';
            }

            if (!is_array($refs)) {
                $problems["$at.price_refs"] = 'must map an environment to a provider price';
                $refs = [];
            }

            foreach ($refs as $environment => $ref) {
                if (!in_array($environment, ['live', 'test'], true) || !is_string($ref) || $ref === '' || strlen($ref) > 191) {
                    $problems["$at.price_refs.$environment"] = 'must be a provider price of 1 to 191 characters for live or test';
                }
            }

            if (!is_array($allowances)) {
                $problems["$at.allowances"] = 'must map an allowance kind to a quantity';
                $allowances = [];
            }

            foreach ($allowances as $kind => $quantity) {
                if (!is_string($kind) || !preg_match(self::CODE, $kind) || !is_int($quantity) || $quantity < 1 || $quantity > self::MAX_ALLOWANCE) {
                    $problems["$at.allowances.$kind"] = 'must be a lowercase kind with a quantity from 1 to ' . self::MAX_ALLOWANCE;
                }
            }

            if (count($problems) === $before) {
                $built[$code] = new Plan($code, $level, $interval, $amount, $currency, trim($sku), trim($title), $productId, $refs, $allowances, $electronic);
            }
        }

        if ($problems !== []) {
            throw new InvalidPlanConfig($problems);
        }

        return new self($levels, $built);
    }

    public function get(?string $code): ?Plan
    {
        return $code === null ? null : ($this->plans[$code] ?? null);
    }

    /** @return array<string, Plan> */
    public function all(): array
    {
        return $this->plans;
    }

    /** @return list<string> lowest first */
    public function levels(): array
    {
        return array_keys($this->ranks);
    }

    /** Rank of a level from 1 (lowest); 0 for no level or an unknown one. */
    public function rank(?string $level): int
    {
        return $level === null ? 0 : ($this->ranks[$level] ?? 0);
    }

    /**
     * Whether moving from $from to $to is an upgrade (1, applied now), a downgrade (-1, at the period end) or no
     * change (0). A higher level is an upgrade; at the same level a longer interval is.
     */
    public function direction(Plan $from, Plan $to): int
    {
        if ($from->code === $to->code) {
            return 0;
        }

        $rank = $this->rank($to->level) <=> $this->rank($from->level);

        if ($rank !== 0) {
            return $rank;
        }

        // Same level and length: the dearer plan is an upgrade; equal plans wait for the period end, which charges nothing now.
        return ($to->months() <=> $from->months()) ?: ($to->amountMinor <=> $from->amountMinor) ?: -1;
    }
}

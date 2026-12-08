<?php

namespace Elcreator\aFinaSubscriptions\Plans;

/** One plan from config: the level it grants, its billing interval and its price including tax. */
final readonly class Plan
{
    public const MONTH = 'month';
    public const YEAR = 'year';
    public const INTERVALS = [self::MONTH, self::YEAR];

    /**
     * @param array<string, string> $priceRefs provider price per environment, used when aFina maps none
     * @param array<string, int> $allowances quantity per allowance kind, granted per paid period
     */
    public function __construct(
        public string $code,
        public string $level,
        public string $interval,
        public int $amountMinor,
        public string $currency,
        public string $sku,
        public string $title,
        public int $productId = 0,
        public array $priceRefs = [],
        public array $allowances = [],
    ) {
    }

    /** Months one period of the plan lasts: the order of intervals of the same level. */
    public function months(): int
    {
        return $this->interval === self::YEAR ? 12 : 1;
    }
}

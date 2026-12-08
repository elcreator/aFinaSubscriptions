<?php

namespace Elcreator\aFinaSubscriptions\Tax;

/** The tax inside a gross amount at a rate in basis points, in integer minor units; net + tax = gross exactly. */
final readonly class TaxSplit
{
    public function __construct(public int $gross, public int $net, public int $tax, public int $rateBp)
    {
    }

    public static function ofGross(int $gross, int $rateBp): self
    {
        if ($gross < 0 || $rateBp < 0) {
            throw new \InvalidArgumentException('Amounts and rates are not negative.');
        }

        // Half up: net = gross * 10000 / (10000 + rate).
        $net = intdiv($gross * 20000 + 10000 + $rateBp, 2 * (10000 + $rateBp));

        return new self($gross, $net, $gross - $net, $rateBp);
    }
}

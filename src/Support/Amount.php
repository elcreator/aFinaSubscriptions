<?php

namespace Elcreator\aFinaSubscriptions\Support;

use Elcreator\aFina\Events\CurrencyTable;

final class Amount
{
    /** Minor units as an amount with its currency by the currency's exponent: `6.90 EUR`, `100 JPY`, `1.500 KWD`. */
    public static function format(int $minor, string $currency): string
    {
        $exponent = CurrencyTable::exponent($currency) ?? 2;
        $digits = str_pad((string) abs($minor), $exponent + 1, '0', STR_PAD_LEFT);
        $major = $exponent === 0 ? $digits : substr($digits, 0, -$exponent) . '.' . substr($digits, -$exponent);

        return ($minor < 0 ? '-' : '') . $major . ' ' . $currency;
    }
}

<?php

namespace App\Printing;

/**
 * Formats stored amounts for reading, without changing them (spec §6.1:
 * stored to 3 decimals, shown with the currency's usual decimals). Digits are
 * always 0-9 (spec §4.4). Rounds half up on the string, never through floats.
 */
final class Money
{
    /** @param int|null $decimals null keeps the significant decimals */
    public static function format(string $value, ?int $decimals): string
    {
        $negative = str_starts_with($value, '-');
        $value = ltrim($value, '-');
        [$int, $frac] = array_pad(explode('.', $value, 2), 2, '');

        if ($decimals === null) {
            $frac = rtrim($frac, '0');
        } else {
            $frac = str_pad($frac, $decimals + 1, '0');
            if ((int) $frac[$decimals] >= 5) {
                $rounded = bcadd($int.'.'.substr($frac, 0, $decimals), $decimals ? '0.'.str_repeat('0', $decimals - 1).'1' : '1', $decimals);
                [$int, $frac] = array_pad(explode('.', $rounded, 2), 2, '');
            }
            $frac = substr($frac, 0, $decimals);
        }

        return ($negative ? '-' : '').self::group($int).($frac !== '' ? '.'.$frac : '');
    }

    /**
     * For reports (spec §6.1): at least the currency's usual decimals, plus any further decimals an
     * amount really has, up to the 3 amounts are stored with, e.g. 113333.333 IQD → "113,333.333",
     * 2500000.000 IQD → "2,500,000", 1.500 USD → "1.50". Rates kept with more decimals show 3.
     */
    public static function exact(string $value, int $decimals): string
    {
        $fraction = rtrim(substr(explode('.', ltrim($value, '-').'.', 3)[1], 0, 3), '0');

        return self::format($value, max($decimals, strlen($fraction)));
    }

    private static function group(string $digits): string
    {
        $digits = ltrim($digits, '0') ?: '0';

        return strrev(implode(',', str_split(strrev($digits), 3)));
    }
}

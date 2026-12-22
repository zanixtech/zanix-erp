<?php

namespace App\Support;

/**
 * Is a value a number the money math (bcmath) can take? PHP's is_numeric()
 * also accepts " 100", "100 " and "1e3", which bcmath refuses with a crash;
 * a document's rules run before its field checks, so they must use this
 * instead and leave anything else for the field checks to explain.
 */
final class Decimal
{
    private const PATTERN = '/^[+-]?(\d+(\.\d*)?|\.\d+)$/';

    /** True when the value, cast to a string, is safe for bcmath: callers may use (string) $value after it. */
    public static function is(mixed $value): bool
    {
        return is_int($value) || ((is_string($value) || is_float($value)) && preg_match(self::PATTERN, (string) $value) === 1);
    }

    /** The value as a bcmath number ("1500", "-2.5"), or null when it isn't one. */
    public static function of(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            // A JSON number from the API: written out in full, never as 1.0E-5.
            return is_finite($value) ? rtrim(rtrim(sprintf('%.9F', $value), '0'), '.') : null;
        }

        return is_string($value) && preg_match(self::PATTERN, $value) ? $value : null;
    }
}

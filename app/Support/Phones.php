<?php

namespace App\Support;

/**
 * Phone numbers compared the way people mean them: 0750 123 4567,
 * +964 750 123 4567, 00964 7501234567 and ٠٧٥٠١٢٣٤٥٦٧ are one number.
 * Spaces, dashes, brackets and Iraq's country code or leading 0 are ignored.
 */
final class Phones
{
    /** Iraq's country code (with + or 00) or the trunk 0, at the start of the digits. */
    private const PREFIX = '^(00964|964|0)';

    /** The number's digits without the prefix; null when it has no digits. */
    public static function key(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) Digits::normalize((string) $phone));
        $key = preg_replace('/'.self::PREFIX.'/', '', $digits);

        return $key === '' || $key === null ? null : $key;
    }

    /** The same key worked out in PostgreSQL, for comparing with stored numbers. */
    public static function sqlKey(string $column): string
    {
        return "regexp_replace(regexp_replace(coalesce({$column}, ''), '\\D', '', 'g'), '".self::PREFIX."', '')";
    }
}

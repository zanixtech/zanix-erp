<?php

namespace App\Support;

/**
 * Converts Arabic-Indic (٠-٩) and Persian/Extended (۰-۹) digits to Western
 * digits 0-9. Every input is normalised before it is stored (spec §4.4).
 */
final class Digits
{
    private const MAP = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return strtr($value, self::MAP);
        }

        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }
}

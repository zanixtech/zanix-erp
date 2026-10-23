<?php

namespace App\Support;

/**
 * Picks the value for the current language from a {locale: text} map, falling
 * back to English (spec §4.3: names and labels can have a value per language).
 */
final class Translatable
{
    /** @param array<string, string>|null $values */
    public static function pick(?array $values, ?string $locale = null): ?string
    {
        if (! $values) {
            return null;
        }

        $locale ??= app()->getLocale();

        return filled($values[$locale] ?? null) ? $values[$locale] : ($values['en'] ?? reset($values) ?: null);
    }
}

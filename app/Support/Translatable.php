<?php

namespace App\Support;

/**
 * Picks the value for the current language from a {locale: text} map
 * (spec §4.3: names and labels can have a value per language). Without one,
 * the English text goes through the product translations, so standard labels
 * like "Company Name" are translated once for every tenant.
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

        if (filled($values[$locale] ?? null)) {
            return $values[$locale];
        }

        $english = $values['en'] ?? reset($values) ?: null;

        return $english === null ? null : __($english, [], $locale);
    }
}

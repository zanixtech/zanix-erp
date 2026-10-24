<?php

namespace App\I18n;

use App\Models\Language;
use App\Models\OwnerUser;
use App\Models\Translation;
use App\Models\TranslationKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Saves translations written by people (spec §2: never machine-translated). */
class TranslationEditor
{
    public function save(TranslationKey $key, string $locale, ?string $value, ?OwnerUser $by): void
    {
        if ($locale === 'en' || ! Language::query()->whereKey($locale)->exists()) {
            throw ValidationException::withMessages(['locale' => __('Choose a language other than English.')]);
        }

        $value = $value === null ? '' : trim($value);

        if ($value === '') {
            Translation::query()->where(['translation_key_id' => $key->id, 'locale' => $locale])->delete();
            DatabaseTranslationLoader::bump($locale);

            return;
        }

        if ($missing = array_diff($key->placeholders(), $this->placeholders($value))) {
            throw ValidationException::withMessages(['value' => __('Keep :placeholders in the translation exactly as in English; Zanix replaces them with names and numbers.', [
                'placeholders' => implode(', ', array_map(fn ($p) => ":{$p}", $missing)),
            ])]);
        }

        DB::connection('central')->transaction(function () use ($key, $locale, $value, $by) {
            Translation::query()->updateOrCreate(
                ['translation_key_id' => $key->id, 'locale' => $locale],
                ['value' => $value, 'source_hash' => $key->source_hash, 'origin' => Translation::MANUAL, 'updated_by' => $by?->id],
            );
            DatabaseTranslationLoader::bump($locale);
        });
    }

    /** @return array{total: int, translated: int, outdated: int, percent: int} */
    public function coverage(string $locale): array
    {
        $total = TranslationKey::query()->whereNotNull('last_seen_at')->count();
        $rows = DB::connection('central')->table('translations')
            ->join('translation_keys', 'translation_keys.id', '=', 'translations.translation_key_id')
            ->where('translations.locale', $locale)->whereNotNull('translation_keys.last_seen_at')
            ->selectRaw('count(*) as translated, count(*) filter (where translations.source_hash <> translation_keys.source_hash) as outdated')
            ->first();

        return [
            'total' => $total,
            'translated' => (int) $rows->translated,
            'outdated' => (int) $rows->outdated,
            'percent' => $total ? (int) floor(100 * ((int) $rows->translated - (int) $rows->outdated) / $total) : 100,
        ];
    }

    /** @return list<string> */
    private function placeholders(string $text): array
    {
        preg_match_all('/:([a-zA-Z_]+)/', $text, $m);

        return array_values(array_unique($m[1]));
    }
}

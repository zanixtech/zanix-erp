<?php

namespace App\I18n;

use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldType;
use App\Models\DocType;
use App\Models\Language;
use App\Models\Translation;
use App\Models\TranslationKey;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

/**
 * Builds the catalogue of English strings the translation editor shows
 * (spec §4.3):
 *  - Zanix's own sentences: every __('...'), trans_choice('...') and
 *
 *    @lang('...') in app/ and resources/views;
 *  - the labels of every doc type in code: its name, field labels and
 *    descriptions, select options and module names (shown through __());
 *  - the groups shipped by Laravel (validation ...) and Filament.
 * Translations that Laravel/Filament ship for enabled languages are imported
 * as "file", then Zanix's own (resources/translations/{locale}.json), so
 * coverage is complete; people's edits ("manual") are never overwritten.
 */
class TranslationScanner
{
    /** Vendor namespaces whose strings users see. */
    public const VENDOR_NAMESPACES = [
        'filament', 'filament-panels', 'filament-forms', 'filament-tables', 'filament-actions',
        'filament-notifications', 'filament-schemas', 'filament-infolists', 'filament-widgets', 'filament-query-builder',
    ];

    /** Laravel's own groups (no namespace). */
    public const LARAVEL_GROUPS = ['validation', 'auth', 'passwords', 'pagination'];

    /** @return array{keys: int, new: int, imported: int} */
    public function scan(): array
    {
        $now = now();
        $new = $imported = 0;
        $seen = [];

        foreach ($this->collect() as [$namespace, $group, $key, $source]) {
            $hash = md5($key);
            $record = TranslationKey::query()->firstOrNew(['namespace' => $namespace, 'group' => $group, 'key_hash' => $hash]);
            $new += $record->exists ? 0 : 1;
            $record->fill(['key' => $key, 'source' => $source, 'source_hash' => md5($source), 'last_seen_at' => $now])->save();
            $seen[] = $record->id;
        }

        foreach (Language::query()->where('code', '!=', 'en')->pluck('code') as $locale) {
            $imported += $this->importShipped($locale);
            $imported += $this->importZanix($locale);
            DatabaseTranslationLoader::bump($locale);
        }

        return ['keys' => count($seen), 'new' => $new, 'imported' => $imported];
    }

    /** @return iterable<array{0: string, 1: string, 2: string, 3: string}> namespace, group, key, English */
    private function collect(): iterable
    {
        foreach (array_unique([...$this->appStrings(), ...$this->metadataStrings()]) as $string) {
            yield ['', '*', $string, $string];
        }

        foreach ($this->groupFiles('en') as [$namespace, $group, $lines]) {
            foreach (Arr::dot($lines) as $key => $value) {
                if (is_string($value) && $value !== '') {
                    yield [$namespace, $group, (string) $key, $value];
                }
            }
        }
    }

    /** @return list<string> */
    private function appStrings(): array
    {
        $finder = (new Finder)->files()->in([app_path(), resource_path('views')])->name(['*.php']);
        $pattern = '/(?:__|trans_choice|@lang)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/s';
        $strings = [];

        foreach ($finder as $file) {
            preg_match_all($pattern, $file->getContents(), $matches);
            foreach ($matches[1] as $literal) {
                $quote = $literal[0];
                $text = stripcslashes(substr($literal, 1, -1));
                if ($quote === "'") {
                    $text = str_replace("\\'", "'", substr($literal, 1, -1));
                    $text = str_replace('\\\\', '\\', $text);
                }
                // Group keys ("filament-panels::...", "validation.required") are handled as groups.
                if ($text !== '' && ! str_contains($text, '::') && ! preg_match('/^[a-z_-]+(\.[a-z0-9_-]+)+$/', $text)) {
                    $strings[$text] = true;
                }
            }
        }

        return array_keys($strings);
    }

    /** @return list<string> labels of the doc types declared in code (they reach the screen through __()). */
    private function metadataStrings(): array
    {
        $strings = [];
        foreach (app(DocTypeRegistry::class)->all() as $definition) {
            $doc = $definition->toAttributes();
            $strings[] = $doc['label']['en'];
            $strings[] = DocType::MODULE_ACRONYMS[$doc['module']] ?? (string) str($doc['module'])->headline(); // see DocType::moduleLabel()
            foreach ($definition->getFields() as $field) {
                $attributes = $field->toAttributes();
                $strings[] = $attributes['label']['en'];
                $strings[] = $attributes['description']['en'] ?? '';
                if ($attributes['fieldtype'] === FieldType::Select) {
                    array_push($strings, ...array_map('trim', explode("\n", (string) $attributes['options'])));
                }
            }
        }

        return array_values(array_filter(array_unique($strings), fn ($s) => trim((string) $s) !== ''));
    }

    /** @return iterable<array{0: string, 1: string, 2: array}> namespace, group, lines */
    private function groupFiles(string $locale): iterable
    {
        // Through the translator: packages register their folders when it is first resolved.
        $hints = app('translator')->getLoader()->namespaces();

        foreach (self::VENDOR_NAMESPACES as $namespace) {
            $dir = isset($hints[$namespace]) ? $hints[$namespace].'/'.$locale : null;
            if (! $dir || ! is_dir($dir)) {
                continue;
            }
            foreach (File::allFiles($dir) as $file) {
                $group = str_replace('\\', '/', substr($file->getRelativePathname(), 0, -4));
                yield [$namespace, $group, (array) require $file->getPathname()];
            }
        }

        foreach (self::LARAVEL_GROUPS as $group) {
            $path = base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/{$locale}/{$group}.php");
            if (is_file($path)) {
                yield ['', $group, (array) require $path];
            }
        }
    }

    /**
     * Imports Zanix's own translations for this language, after Laravel's and Filament's so
     * they can correct them. The file groups strings like the catalogue: "*" for Zanix's
     * sentences (keyed by the English), "namespace::group" or "group" for the others.
     * Only strings still in the catalogue are imported; people's edits are never touched.
     */
    private function importZanix(string $locale): int
    {
        $path = resource_path("translations/{$locale}.json");
        if (! is_file($path)) {
            return 0;
        }
        $file = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $count = 0;

        DB::connection('central')->transaction(function () use ($file, $locale, &$count) {
            foreach ($file as $where => $lines) {
                [$namespace, $group] = str_contains($where, '::') ? explode('::', $where, 2) : ['', $where];
                $keys = TranslationKey::query()->where(['namespace' => $namespace, 'group' => $group])
                    ->whereIn('key_hash', array_map('md5', array_map('strval', array_keys($lines))))->get()->keyBy('key');
                $existing = Translation::query()->where('locale', $locale)->whereIn('translation_key_id', $keys->pluck('id'))->get()->keyBy('translation_key_id');

                foreach ($lines as $key => $value) {
                    $record = $keys->get((string) $key);
                    if (! $record || ! is_string($value) || $value === '' || $existing->get($record->id)?->origin === Translation::MANUAL) {
                        continue;
                    }
                    Translation::query()->updateOrCreate(
                        ['translation_key_id' => $record->id, 'locale' => $locale],
                        ['value' => $value, 'source_hash' => $record->source_hash, 'origin' => Translation::FILE],
                    );
                    $count++;
                }
            }
        });

        return $count;
    }

    /** Imports translations shipped for this language; never touches people's edits. */
    private function importShipped(string $locale): int
    {
        $count = 0;
        $keys = TranslationKey::query()->where('namespace', '!=', '')->orWhere('group', '!=', '*')->get()
            ->keyBy(fn (TranslationKey $k) => "{$k->namespace}|{$k->group}|{$k->key}");

        DB::connection('central')->transaction(function () use ($locale, $keys, &$count) {
            foreach ($this->groupFiles($locale) as [$namespace, $group, $lines]) {
                foreach (Arr::dot($lines) as $key => $value) {
                    $record = $keys->get("{$namespace}|{$group}|{$key}");
                    if (! $record || ! is_string($value) || $value === '') {
                        continue;
                    }

                    $existing = Translation::query()->where(['translation_key_id' => $record->id, 'locale' => $locale])->first();
                    if ($existing?->origin === Translation::MANUAL) {
                        continue;
                    }

                    Translation::query()->updateOrCreate(
                        ['translation_key_id' => $record->id, 'locale' => $locale],
                        ['value' => $value, 'source_hash' => $record->source_hash, 'origin' => Translation::FILE],
                    );
                    $count++;
                }
            }
        });

        return $count;
    }
}

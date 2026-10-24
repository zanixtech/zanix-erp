<?php

namespace App\I18n;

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
 *  - the groups shipped by Laravel (validation ...) and Filament.
 * Translations that Laravel/Filament ship for enabled languages are imported
 * as "file" so coverage is complete; people's edits ("manual") are never
 * overwritten.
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
            DatabaseTranslationLoader::bump($locale);
        }

        return ['keys' => count($seen), 'new' => $new, 'imported' => $imported];
    }

    /** @return iterable<array{0: string, 1: string, 2: string, 3: string}> namespace, group, key, English */
    private function collect(): iterable
    {
        foreach ($this->appStrings() as $string) {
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

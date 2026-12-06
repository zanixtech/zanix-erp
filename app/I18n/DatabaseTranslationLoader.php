<?php

namespace App\I18n;

use App\Models\Language;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Translations as data (spec §4.3): the strings shipped with Laravel and
 * Filament, with the database (written by people in the translation editor)
 * on top. Cached per language and group; any edit bumps the language's
 * version, so every server and tenant picks it up.
 *
 * Also makes the page direction data: Filament reads
 * filament-panels::layout.direction, which here comes from the language's
 * row, so a new right-to-left language needs no code.
 */
class DatabaseTranslationLoader implements Loader
{
    /** @var array<string, array{0: int, 1: int}> locale => [version, read at] */
    private static array $versions = [];

    public function __construct(private readonly Loader $files) {}

    public function load($locale, $group, $namespace = null): array
    {
        $lines = $this->files->load($locale, $group, $namespace);
        $ns = ($namespace === null || $namespace === '*') ? '' : $namespace;

        try {
            $version = $this->version($locale);
            $db = Cache::remember("zx-translations:{$locale}:{$ns}:{$group}:{$version}", now()->addDay(), fn () => $this->fromDatabase($locale, $ns, $group));
        } catch (Throwable) {
            $db = []; // database not ready (fresh install, migrations): files only
        }

        $lines = $group === '*' ? array_merge($lines, $db) : array_replace_recursive($lines, $this->undot($db));

        if ($ns === 'filament-panels' && $group === 'layout') {
            $lines['direction'] = Language::directionOf($locale);
        }

        return $lines;
    }

    public function addNamespace($namespace, $hint)
    {
        $this->files->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path)
    {
        $this->files->addJsonPath($path);
    }

    public function namespaces()
    {
        return $this->files->namespaces();
    }

    /** Call after changing translations of a language. */
    public static function bump(string $locale): void
    {
        DB::connection('central')->statement(
            'insert into translation_versions (locale, version) values (?, 2) on conflict (locale) do update set version = translation_versions.version + 1',
            [$locale],
        );
        unset(self::$versions[$locale]);

        // The translator keeps loaded groups for the rest of the request; drop them so the edit shows at once.
        if (app()->resolved('translator')) {
            app('translator')->setLoaded([]);
        }
    }

    /** Forget the versions read so far (tests: a rolled-back transaction can lower a version, which never happens on a server). */
    public static function forgetVersions(): void
    {
        self::$versions = [];
    }

    private function version(string $locale): int
    {
        // Re-read at most every 30 s, so long-running queue workers see edits too.
        if (! isset(self::$versions[$locale]) || self::$versions[$locale][1] < time() - 30) {
            $version = (int) (DB::connection('central')->table('translation_versions')->where('locale', $locale)->value('version') ?? 1);
            self::$versions[$locale] = [$version, time()];
        }

        return self::$versions[$locale][0];
    }

    /** @return array<string, string> key => value */
    private function fromDatabase(string $locale, string $namespace, string $group): array
    {
        return DB::connection('central')->table('translations')
            ->join('translation_keys', 'translation_keys.id', '=', 'translations.translation_key_id')
            ->where('translations.locale', $locale)
            ->where('translation_keys.namespace', $namespace)
            ->where('translation_keys.group', $group)
            ->pluck('translations.value', 'translation_keys.key')
            ->all();
    }

    /** @param array<string, string> $lines dot keys ("messages.failed") into nested arrays */
    private function undot(array $lines): array
    {
        $nested = [];
        foreach ($lines as $key => $value) {
            data_set($nested, $key, $value);
        }

        return $nested;
    }
}

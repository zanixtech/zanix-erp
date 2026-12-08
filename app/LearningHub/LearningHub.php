<?php

namespace App\LearningHub;

use App\Frontend\ReactUrl;
use App\Models\Language;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\CommonMark\Extension\Table\TableExtension;

/**
 * The Learning Hub (spec §9.2): one source for inside Zanix and the public
 * website. English pages are written in the code (docs/learning-hub/en, by
 * Claude); Kurdish and Arabic versions and videos are added by the team in
 * the owner portal. A translation remembers the English it was made from, so
 * each page shows which languages are done, out of date or missing.
 */
class LearningHub
{
    public const DONE = 'done';

    public const OUTDATED = 'outdated';

    public const MISSING = 'missing';

    /** @var array<string, array{slug: string, title: string, module: string, screens: list<string>, body: string, hash: string}>|null */
    private ?array $english = null;

    /** @return array<string, array{slug: string, title: string, module: string, screens: list<string>, body: string, hash: string}> */
    public function english(): array
    {
        if ($this->english !== null) {
            return $this->english;
        }
        $pages = [];
        foreach (glob(base_path('docs/learning-hub/en/*.md')) as $file) {
            $text = (string) file_get_contents($file);
            $meta = [];
            if (preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $text, $m)) {
                foreach (explode("\n", $m[1]) as $line) {
                    if (preg_match('/^(\w+):\s*(.*)$/', trim($line), $kv)) {
                        $meta[$kv[1]] = $kv[2];
                    }
                }
                $text = substr($text, strlen($m[0]));
            }
            $slug = basename($file, '.md');
            $body = preg_replace('/^#\s+.*\n+/', '', ltrim($text), 1); // the title is shown separately
            $pages[$slug] = [
                'slug' => $slug, 'title' => $meta['title'] ?? Str::headline($slug), 'module' => $meta['module'] ?? 'core',
                'screens' => array_values(array_filter(array_map('trim', explode(',', trim($meta['screens'] ?? '', '[] '))))),
                'body' => trim($body), 'hash' => md5(($meta['title'] ?? '')."\n".trim($body)),
            ];
        }
        uasort($pages, fn ($a, $b) => [$a['module'], $a['title']] <=> [$b['module'], $b['title']]);

        return $this->english = $pages;
    }

    /** @return list<string> the languages the team translates into */
    public function locales(): array
    {
        return Language::enabled()->pluck('code')->reject(fn ($c) => $c === 'en')->values()->all();
    }

    /** @return array<string, string> locale => done | outdated | missing */
    public function statuses(string $slug): array
    {
        $hash = $this->english()[$slug]['hash'] ?? null;
        $rows = $this->rows($slug);

        return collect($this->locales())->mapWithKeys(fn ($locale) => [$locale => match (true) {
            blank($rows[$locale]->body ?? null) => self::MISSING,
            $rows[$locale]->source_hash !== $hash => self::OUTDATED,
            default => self::DONE,
        }])->all();
    }

    /**
     * A page for reading, in $locale when translated (even if out of date, with a note), else in English.
     *
     * @return array{slug: string, title: string, module: string, html: string, locale: string, note: ?string, video: ?string, statuses: array<string, string>}|null
     */
    public function page(string $slug, string $locale): ?array
    {
        $english = $this->english()[$slug] ?? null;
        if (! $english) {
            return null;
        }
        $rows = $this->rows($slug);
        $statuses = $this->statuses($slug);
        $translated = $locale !== 'en' && ($statuses[$locale] ?? self::MISSING) !== self::MISSING;
        $row = $translated ? $rows[$locale] : null;

        return [
            'slug' => $slug, 'module' => $english['module'],
            'title' => $row?->title ?: $english['title'],
            'html' => $this->html($row ? (string) $row->body : $english['body']),
            'locale' => $row ? $locale : 'en',
            'note' => match (true) {
                $locale === 'en' => null,
                ! $translated => __('This page isn\'t translated yet; here it is in English.'),
                $statuses[$locale] === self::OUTDATED => __('The English page changed after this translation was made; some parts may be missing.'),
                default => null,
            },
            'video' => self::embed(($rows[$locale]->video_url ?? null) ?: ($rows['en']->video_url ?? null)),
            'statuses' => $statuses,
        ];
    }

    /** @return array<string, list<array{slug: string, title: string}>> module => its pages, titles in $locale where translated */
    public function index(string $locale): array
    {
        $titles = DB::connection('central')->table('learning_hub_translations')->where('locale', $locale)->whereNotNull('body')->pluck('title', 'slug');

        return collect($this->english())->groupBy('module')
            ->map(fn ($pages) => $pages->map(fn ($p) => ['slug' => $p['slug'], 'title' => ($titles[$p['slug']] ?? null) ?: $p['title']])->values()->all())->all();
    }

    /** Where the help button on a screen goes (spec §9.2): the screen's page, or the first page. */
    public function helpUrl(string $path): string
    {
        $slug = str_starts_with(trim($path, '/'), 'help/') ? null : $this->forScreen($path);

        return self::pageUrl($slug ?? array_key_first($this->english()));
    }

    /** A Learning Hub page inside Zanix: /next/help/{slug}, in the current company. */
    public static function pageUrl(string $slug, bool $absolute = true): string
    {
        return ReactUrl::to('help/'.$slug, absolute: $absolute);
    }

    /**
     * The page about a screen, from its path inside Zanix (e.g. "d/sales_invoice/12", "pos", "crm/pipeline").
     * A page naming that exact screen wins over a general one ("documents.edit"). The React
     * screens (/next/...) have the same pages as the screens they replace.
     */
    public function forScreen(string $path): ?string
    {
        $path = preg_replace('~^next/~', '', trim($path, '/'));
        $best = null;
        $score = 0;
        foreach ($this->english() as $slug => $page) {
            foreach ($page['screens'] as $screen) {
                $key = preg_replace('/^documents\.(list|create|edit):/', 'd/', $screen);
                $points = match (true) {
                    str_starts_with($key, 'documents.') => str_starts_with($path, 'd/') ? 1 : 0,
                    $key !== '' && ($path === $key || str_starts_with($path, $key.'/')) => strlen($key) + 1,
                    default => 0,
                };
                if ($points > $score) {
                    [$best, $score] = [$slug, $points];
                }
            }
        }

        // A document with no page of its own: its module's main page, e.g. a brand → stock basics.
        if ($score <= 1 && preg_match('~^d/([a-z0-9_]+)~', $path, $m) && tenancy()->initialized
            && ($module = DB::table('doc_types')->where('name', $m[1])->value('module'))) {
            $best = collect($this->english())->firstWhere('module', ['setup' => 'core', 'stock' => 'stock', 'accounting' => 'accounting'][$module] ?? $module)['slug'] ?? $best;
        }

        return $best;
    }

    public function save(string $slug, string $locale, ?string $title, ?string $body, ?string $video, ?string $by): void
    {
        abort_unless(isset($this->english()[$slug]), 404);
        DB::connection('central')->table('learning_hub_translations')->updateOrInsert(['slug' => $slug, 'locale' => $locale], [
            'title' => $locale === 'en' ? null : (filled($title) ? trim($title) : null),
            'body' => $locale === 'en' ? null : (filled($body) ? trim($body) : null),
            // Saving a translation marks it as made from today's English.
            'source_hash' => $locale === 'en' || blank($body) ? null : $this->english()[$slug]['hash'],
            'video_url' => filled($video) ? trim($video) : null, 'updated_by' => $by, 'updated_at' => now(), 'created_at' => now(),
        ]);
    }

    /** @return array<string, object> locale => its row */
    private function rows(string $slug): array
    {
        return DB::connection('central')->table('learning_hub_translations')->where('slug', $slug)->get()->keyBy('locale')->all();
    }

    private function html(string $markdown): string
    {
        return (string) Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false], [new TableExtension]);
    }

    /** A YouTube or Vimeo link as an embeddable address (privacy-friendly), else null. */
    public static function embed(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        if (preg_match('~(?:youtube\.com/watch\?v=|youtu\.be/|youtube\.com/embed/)([\w-]{11})~', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/'.$m[1];
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
            return 'https://player.vimeo.com/video/'.$m[1];
        }

        return null;
    }
}

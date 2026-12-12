<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\Area;
use App\LearningHub\LearningHub;
use App\Models\Language;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner portal → Learning Hub (spec §9.2): every page with which languages are
 * done, out of date or missing; translate a page beside its English, and add its
 * video. Claude writes the English pages in the code; people write the rest.
 * For the owner and support.
 */
final class LearningHubController
{
    public function __construct(private readonly LearningHub $hub) {}

    public function index(): Response
    {
        $this->allow();
        $languages = $this->languages();

        return Inertia::render('Owner/LearningHub', [
            'languages' => collect($languages)->map(fn (string $name, string $code) => ['code' => $code, 'name' => $name])->values()->all(),
            'pages' => collect($this->hub->english())->map(fn (array $p) => [
                'slug' => $p['slug'],
                'title' => $p['title'],
                'statuses' => $this->hub->statuses($p['slug']),
                'urls' => collect($languages)->map(fn (string $name, string $code) => $this->url("{$p['slug']}/{$code}"))->all(),
            ])->values()->all(),
        ]);
    }

    public function edit(string $slug, string $locale): Response
    {
        $this->allow();
        [$english, $languages] = $this->find($slug, $locale);
        $row = DB::connection('central')->table('learning_hub_translations')->where(['slug' => $slug, 'locale' => $locale])->first();

        return Inertia::render('Owner/LearningHubPage', [
            'page' => [
                'slug' => $slug,
                'locale' => $locale,
                'language' => $languages[$locale],
                'dir' => Language::directionOf($locale),
                'englishTitle' => $english['title'],
                'englishBody' => $english['body'],
                'status' => $locale === 'en' ? null : ($this->hub->statuses($slug)[$locale] ?? LearningHub::MISSING),
            ],
            'values' => [
                'title' => (string) ($row->title ?? ''),
                'body' => (string) ($row->body ?? ''),
                'video' => (string) ($row->video_url ?? ''),
            ],
            'saveUrl' => $this->url("{$slug}/{$locale}"),
            'listUrl' => $this->url(),
        ]);
    }

    public function update(Request $request, string $slug, string $locale): RedirectResponse
    {
        $this->allow();
        $this->find($slug, $locale);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string'],
            'video' => ['nullable', 'url', 'max:500'],
        ], [], ['title' => __('Title'), 'body' => __('Page'), 'video' => __('Video')]);
        if (filled($data['video'] ?? null) && ! LearningHub::embed($data['video'])) {
            throw ValidationException::withMessages(['video' => __('Use a YouTube or Vimeo link.')]);
        }

        $this->hub->save($slug, $locale, $data['title'] ?? null, $data['body'] ?? null, $data['video'] ?? null, $request->user('owner')?->name);
        Notice::success(__('Saved.'))->send();

        return redirect($this->url("{$slug}/{$locale}"));
    }

    /** @return array{0: array{slug: string, title: string, module: string, screens: list<string>, body: string, hash: string}, 1: array<string, string>} */
    private function find(string $slug, string $locale): array
    {
        $english = $this->hub->english()[$slug]
            ?? abort(404, __('There is no Learning Hub page ":slug". Open the Learning Hub list again and choose a page.', ['slug' => $slug]));
        $languages = $this->languages();
        abort_unless(isset($languages[$locale]), 404, __('":locale" is not an enabled language. Choose a language from the Learning Hub list, or enable it under Languages first.', ['locale' => $locale]));

        return [$english, $languages];
    }

    /** @return array<string, string> code => name, English included (for its video) */
    private function languages(): array
    {
        return Language::enabled()->pluck('native_name', 'code')->all();
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->managesCustomers(), 403, __('Only the owner and support staff can edit the Learning Hub. Ask the owner if a page needs changing.'));
    }

    private function url(string $rest = ''): string
    {
        return Area::Owner->url(rtrim('learning-hub/'.$rest, '/'));
    }
}

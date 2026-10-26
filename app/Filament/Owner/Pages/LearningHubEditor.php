<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\LearningHub\LearningHub;
use App\Models\Language;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * The team's Learning Hub desk (spec §9.2): every page with which languages are
 * done, out of date or missing; translate a page beside its English, and add its
 * video. Claude writes the English pages in the code; people write the rest.
 */
class LearningHubEditor extends Page
{
    protected string $view = 'filament.owner.pages.learning-hub-editor';

    protected static ?string $slug = 'learning-hub';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected Width|string|null $maxContentWidth = Width::Full;

    public ?string $pageSlug = null;

    public string $locale = 'ckb';

    public ?string $pageTitle = null;

    public ?string $body = null;

    public ?string $video = null;

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->managesCustomers(); // owner and support
    }

    public static function getNavigationLabel(): string
    {
        return __('Learning Hub');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Learning Hub');
    }

    /** @return list<array{slug: string, title: string, module: string, statuses: array<string, string>}> */
    public function pages(): array
    {
        $hub = app(LearningHub::class);

        return collect($hub->english())->map(fn ($p) => ['slug' => $p['slug'], 'title' => $p['title'], 'module' => $p['module'], 'statuses' => $hub->statuses($p['slug'])])->values()->all();
    }

    /** @return array<string, string> code => name, English included (for its video) */
    public function languages(): array
    {
        return Language::enabled()->pluck('native_name', 'code')->all();
    }

    public function open(string $slug, string $locale): void
    {
        $row = DB::connection('central')->table('learning_hub_translations')->where(['slug' => $slug, 'locale' => $locale])->first();
        [$this->pageSlug, $this->locale] = [$slug, $locale];
        [$this->pageTitle, $this->body, $this->video] = [$row?->title, $row?->body, $row?->video_url];
    }

    public function english(): ?array
    {
        return $this->pageSlug ? app(LearningHub::class)->english()[$this->pageSlug] ?? null : null;
    }

    public function save(): void
    {
        $this->validate(['video' => ['nullable', 'url', 'max:500'], 'pageTitle' => ['nullable', 'max:200']]);
        if (filled($this->video) && ! LearningHub::embed($this->video)) {
            $this->addError('video', __('Use a YouTube or Vimeo link.'));

            return;
        }
        app(LearningHub::class)->save((string) $this->pageSlug, $this->locale, $this->pageTitle, $this->body, $this->video, auth('owner')->user()?->name);
        Notification::make()->success()->title(__('Saved.'))->send();
    }
}

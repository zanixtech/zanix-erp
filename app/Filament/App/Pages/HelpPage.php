<?php

namespace App\Filament\App\Pages;

use App\Filament\MovedToReact;
use App\LearningHub\LearningHub;
use App\Models\Language;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;

/**
 * A Learning Hub page inside Zanix (spec §9.2), opened by the help button on
 * any screen: in the user's language when the team has translated it, else
 * in English, with its video and which languages are done.
 */
class HelpPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.help';

    protected static ?string $slug = 'help/{page}';

    protected static bool $shouldRegisterNavigation = false;

    public string $page;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'help';
    }

    public function mount(string $page): void
    {
        abort_unless($this->pageContent() !== null, 404);
        $this->page = $page;
    }

    public function pageContent(): ?array
    {
        return app(LearningHub::class)->page($this->page ?? request()->route('page'), app()->getLocale());
    }

    public function getTitle(): string|Htmlable
    {
        return $this->pageContent()['title'] ?? __('Learning Hub');
    }

    /** @return array<string, list<array{slug: string, title: string}>> */
    public function contents(): array
    {
        return app(LearningHub::class)->index(app()->getLocale());
    }

    public function languageName(string $code): string
    {
        return Language::enabled()->firstWhere('code', $code)?->native_name ?? $code;
    }

    public static function urlFor(string $slug): string
    {
        return static::getUrl(['page' => $slug]);
    }
}

<?php

namespace App\Filament\App\Pages;

use App\Filament\MovedToReact;
use App\Models\Release;
use App\Updates\Releases;
use App\Updates\VersionScreen;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** "Zanix version" (spec §4.8): which version this company runs, and the updates waiting for it. Anyone may look; administrators update. */
class VersionPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.version';

    protected static ?string $slug = 'zanix-version';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'zanix-version';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Zanix version');
    }

    public function version(): string
    {
        return (string) (tenant()?->app_version ?: '—');
    }

    public function since(): ?string
    {
        $at = tenant()?->app_version_at;

        return $at ? Carbon::parse($at)->toDateString() : null;
    }

    /** @return array{release: Release, waiting: Collection<int, Release>, mandatory: bool, deadline: ?Carbon}|null */
    public function pending(): ?array
    {
        return tenant() ? app(Releases::class)->pendingFor(tenant()) : null;
    }

    public function isAdmin(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')->label(__('Check for updates'))->icon('heroicon-o-arrow-path')->color('gray')
                ->action(fn () => app(VersionScreen::class)->check(tenant())->send()),
        ];
    }
}

<?php

namespace App\Filament\App\Pages;

use App\Http\Controllers\UpdateController;
use App\Models\Release;
use App\Updates\Releases;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** "Zanix version" (spec §4.8): which version this company runs, and the updates waiting for it. Anyone may look; administrators update. */
class VersionPage extends Page
{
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
                ->action(function () {
                    session()->forget(UpdateController::LATER); // "Later" no longer hides the window
                    $pending = $this->pending();
                    $pending
                        ? Notification::make()->info()->title(trans_choice(':count update is waiting: Zanix :version.|:count updates are waiting, up to Zanix :version.', $pending['waiting']->count(), ['version' => $pending['release']->version]))->send()
                        : Notification::make()->success()->title(__('Zanix is up to date (:version).', ['version' => $this->version()]))->send();
                }),
        ];
    }
}

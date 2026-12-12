<?php

namespace App\Filament\App\Pages\Security;

use App\Filament\MovedToReact;
use App\Models\UserSession;
use App\Security\SessionTracker;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/** "Where you're signed in": see your devices and sign out the others (spec §4.9). */
class MySessions extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.security.my-sessions';

    protected static ?string $slug = 'my-sessions';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'my-sessions';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Where you\'re signed in');
    }

    public function getCurrentSessionId(): ?int
    {
        return app(SessionTracker::class)->current(request())?->id;
    }

    /** @return Collection<int, UserSession> */
    public function getSessions()
    {
        return UserSession::query()->live()->where('user_id', auth()->id())->orderByDesc('last_active_at')->get();
    }

    public function signOutDevice(int $sessionId): void
    {
        abort_if($sessionId === $this->getCurrentSessionId(), 422);

        $session = app(SessionTracker::class)->signOutDevice(auth()->user(), $sessionId, 'removed');

        Notification::make()->success()->title(__(':device is signed out.', ['device' => $session->device_label]))->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('signOutOthers')->label(__('Sign out all other devices'))->color('danger')
                ->requiresConfirmation()
                ->visible(fn () => $this->getSessions()->count() > 1)
                ->action(function () {
                    app(SessionTracker::class)->signOutOthers(auth()->user(), app(SessionTracker::class)->current(request()));
                    Notification::make()->success()->title(__('All other devices are signed out.'))->send();
                }),
        ];
    }
}

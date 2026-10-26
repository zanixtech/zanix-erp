<?php

namespace App\Filament\App\Pages\Security;

use App\Models\UserSession;
use App\Security\SecuritySettings;
use App\Security\SessionTracker;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

/**
 * Shown after signing in on a third device (spec §4.9: at most 2 devices at
 * once). The user signs out one of the others, or cancels.
 */
class DeviceLimit extends Page
{
    protected string $view = 'filament.app.pages.security.device-limit';

    protected static ?string $slug = 'device-limit';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'device-limit';
    }

    public function getTitle(): string|Htmlable
    {
        return __('You are signed in on too many devices');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Each account can be signed in on :max devices at once. Sign out one of these to continue here.', ['max' => SecuritySettings::MAX_DEVICES]);
    }

    /** @return Collection<int, UserSession> */
    public function getOtherSessions()
    {
        $tracker = app(SessionTracker::class);

        return $tracker->otherLiveSessions(auth()->user(), $tracker->current(request()))->get();
    }

    public function signOutDevice(int $sessionId): void
    {
        $tracker = app(SessionTracker::class);
        $session = UserSession::query()->where('user_id', auth()->id())->findOrFail($sessionId);
        $tracker->end($session, 'limit', auth()->user());

        if (($current = $tracker->current(request())) && $tracker->activatePendingIfRoom($current)) {
            $this->redirect(Filament::getUrl(), navigate: false);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancel')->label(__('Cancel and sign me out'))->color('gray')
                ->action(function () {
                    Filament::auth()->logout();
                    session()->invalidate();
                    session()->regenerateToken();
                    $this->redirect(Filament::getLoginUrl());
                }),
        ];
    }
}

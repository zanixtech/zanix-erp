<?php

namespace App\Http\Middleware;

use App\Filament\App\Pages\Security\DeviceLimit;
use App\Models\User;
use App\Models\UserSession;
use App\Security\SecuritySettings;
use App\Security\SessionTracker;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every signed-in request to the ERP (spec §4.9):
 *  - a device signed out elsewhere is signed out here;
 *  - an idle session ends after the company's timeout;
 *  - a sign-in over the 2-device limit waits on the "choose a device" page;
 *  - activity is recorded (at most once a minute).
 */
class EnforceSessionSecurity
{
    public function __construct(private readonly SessionTracker $tracker) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $session = $this->tracker->current($request) ?? $this->tracker->signedIn($user, $request);

        if ($session->revoked_at) {
            return $this->signOut($request, $session->revoked_reason === 'idle'
                ? __('You were signed out after :minutes minutes without activity. Sign in again to continue.', ['minutes' => SecuritySettings::current()->idleTimeoutMinutes])
                : __('This device was signed out from your account. Sign in again to continue.'));
        }

        $idleMinutes = SecuritySettings::current()->idleTimeoutMinutes;
        if ($session->last_active_at->lt(now()->subMinutes($idleMinutes))) {
            $this->tracker->end($session, 'idle', $user);

            return $this->signOut($request, __('You were signed out after :minutes minutes without activity. Sign in again to continue.', ['minutes' => $idleMinutes]));
        }

        if ($session->status === UserSession::PENDING && ! $this->tracker->activatePendingIfRoom($session)
            && ! $request->routeIs(DeviceLimit::getRouteName(), 'zanix.next.device-limit*', '*livewire.update', 'zanix.next.logout', 'filament.*.auth.logout')) {
            return redirect()->to(DeviceLimit::getUrl());
        }

        if ($session->last_active_at->lt(now()->subMinute())) {
            $session->forceFill(['last_active_at' => now(), 'ip_address' => $request->ip()])->save();
        }

        return $next($request);
    }

    private function signOut(Request $request, string $message): Response
    {
        Filament::auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('zanix.signed_out', $message);

        return $request->expectsJson()
            ? response()->json(['message' => $message], 401)
            : redirect()->to('/next/login');
    }
}

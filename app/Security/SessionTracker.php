<?php

namespace App\Security;

use App\Demo\Demo;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserSession;
use App\Notifications\NewDeviceSignIn;
use App\Permissions\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Keeps one row per signed-in browser (spec §4.9) so users can see where
 * they are signed in and sign out other devices, the 2-device limit can be
 * enforced, and idle sessions end. The row is found through a token kept in
 * the Laravel session, which survives session id regeneration.
 */
class SessionTracker
{
    public const SESSION_KEY = 'zx_session_token';

    public const DEVICE_COOKIE = 'zx_device';

    public function __construct(private readonly SecurityLog $log) {}

    /** Called once per sign-in. */
    public function signedIn(User $user, Request $request): UserSession
    {
        $deviceId = $this->deviceId($request);
        $label = DeviceLabel::from($request->userAgent());

        $hadDevices = UserDevice::query()->where('user_id', $user->id)->exists();
        $device = UserDevice::query()->firstOrNew(['user_id' => $user->id, 'device_id' => $deviceId]);
        $isNewDevice = ! $device->exists;
        $device->fill(['device_label' => $label, 'last_seen_at' => now(), 'first_seen_at' => $device->first_seen_at ?? now()])->save();

        $session = UserSession::query()->create([
            'token' => (string) Str::uuid(),
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'device_label' => $label,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            // Over the device limit: wait until the user signs out another device.
            // (The shared demo user is everyone's at once: no limit there.)
            'status' => ! Demo::isDemoUser($user) && $this->otherLiveSessions($user, null)->count() >= SecuritySettings::MAX_DEVICES ? UserSession::PENDING : UserSession::ACTIVE,
            'last_active_at' => now(),
        ]);
        session()->put(self::SESSION_KEY, $session->token);

        $this->log->record(SecurityLog::LOGIN_SUCCEEDED, ['device' => $label], $user, $user);

        // The very first sign-in isn't "new"; any later unknown browser is.
        if ($isNewDevice && $hadDevices && ! Demo::isDemoUser($user)) {
            $this->log->record(SecurityLog::LOGIN_NEW_DEVICE, ['device' => $label, 'ip' => $request->ip()], $user, $user);
            $user->notify(new NewDeviceSignIn($session));
        }

        return $session;
    }

    public function current(Request $request): ?UserSession
    {
        $token = session()->get(self::SESSION_KEY);

        return $token ? UserSession::query()->where('token', $token)->first() : null;
    }

    /** Live sessions of the user other than this one. */
    public function otherLiveSessions(User $user, ?UserSession $except)
    {
        return UserSession::query()->live()->where('user_id', $user->id)
            ->where('status', UserSession::ACTIVE)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->orderByDesc('last_active_at');
    }

    /** Signs out one device. A pending session waiting for a slot becomes active. */
    public function end(UserSession $session, string $reason, ?User $by = null): void
    {
        if ($session->revoked_at) {
            return;
        }

        $session->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
        $this->log->record(SecurityLog::SESSION_ENDED, ['device' => $session->device_label, 'reason' => $reason], $session->user, $by);
    }

    /** Signs out one of the user's own devices. */
    public function signOutDevice(User $user, int $sessionId, string $reason): UserSession
    {
        $session = UserSession::query()->where('user_id', $user->id)->findOrFail($sessionId);
        $this->end($session, $reason, $user);

        return $session;
    }

    /** Signs out every device of the user except this one. */
    public function signOutOthers(User $user, ?UserSession $current): void
    {
        foreach (UserSession::query()->live()->where('user_id', $user->id)->get() as $session) {
            if ($session->id !== $current?->id) {
                $this->end($session, 'removed', $user);
            }
        }
    }

    public function activatePendingIfRoom(UserSession $session): bool
    {
        if ($session->status !== UserSession::PENDING) {
            return true;
        }

        if ($this->otherLiveSessions($session->user, $session)->count() < SecuritySettings::MAX_DEVICES) {
            $session->update(['status' => UserSession::ACTIVE]);

            return true;
        }

        return false;
    }

    private function deviceId(Request $request): string
    {
        $id = $request->cookie(self::DEVICE_COOKIE);

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9]{40}$/', $id)) {
            $id = Str::random(40);
            Cookie::queue(Cookie::make(self::DEVICE_COOKIE, $id, 60 * 24 * 730, httpOnly: true, sameSite: 'lax'));
        }

        return $id;
    }
}

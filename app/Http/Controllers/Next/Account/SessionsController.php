<?php

namespace App\Http\Controllers\Next\Account;

use App\Frontend\ReactUrl;
use App\Models\User;
use App\Models\UserSession;
use App\Notices\Notice;
use App\Security\SecuritySettings;
use App\Security\SessionTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "Where you're signed in", and the page after signing in on one device too many (spec §4.9). */
final class SessionsController
{
    public function __construct(private readonly SessionTracker $tracker) {}

    public function mine(Request $request): Response
    {
        $current = $this->tracker->current($request);

        return Inertia::render('Account/Sessions', [
            'sessions' => UserSession::query()->live()->where('user_id', $request->user()->id)->orderByDesc('last_active_at')->get()
                ->map(fn (UserSession $s) => $this->row($s) + [
                    'signedIn' => $s->created_at->format('Y-m-d H:i'),
                    'current' => $s->id === $current?->id,
                    'signOutUrl' => $s->id === $current?->id ? null : ReactUrl::to("my-sessions/{$s->id}", absolute: false),
                ])->all(),
            'signOutOthersUrl' => ReactUrl::to('my-sessions', absolute: false),
        ]);
    }

    public function signOut(Request $request, string $subdomain, int $id): RedirectResponse
    {
        abort_if($id === $this->tracker->current($request)?->id, 422, __('This is the device you are using. Use "Sign out" in your menu instead.'));
        $session = $this->tracker->signOutDevice($this->user($request), $id, 'removed');
        Notice::success(__(':device is signed out.', ['device' => $session->device_label]))->send();

        return back();
    }

    public function signOutOthers(Request $request): RedirectResponse
    {
        $this->tracker->signOutOthers($this->user($request), $this->tracker->current($request));
        Notice::success(__('All other devices are signed out.'))->send();

        return back();
    }

    /** At most two devices at once: sign out one of the others to continue here, or cancel and sign out. */
    public function limit(Request $request): Response|RedirectResponse
    {
        $current = $this->tracker->current($request);
        if (! $current || $current->status !== UserSession::PENDING) {
            return redirect(ReactUrl::to('', absolute: false));
        }

        return Inertia::render('Account/DeviceLimit', [
            'intro' => __('Each account can be signed in on :max devices at once. Sign out one of these to continue here.', ['max' => SecuritySettings::MAX_DEVICES]),
            'sessions' => $this->tracker->otherLiveSessions($this->user($request), $current)->get()
                ->map(fn (UserSession $s) => $this->row($s) + ['signOutUrl' => ReactUrl::to("device-limit/{$s->id}", absolute: false)])->all(),
        ]);
    }

    public function freeSlot(Request $request, string $subdomain, int $id): RedirectResponse
    {
        $this->tracker->signOutDevice($this->user($request), $id, 'limit');
        $current = $this->tracker->current($request);

        return $current && $this->tracker->activatePendingIfRoom($current)
            ? redirect(ReactUrl::to('', absolute: false))
            : back();
    }

    /** @return array<string, mixed> */
    private function row(UserSession $s): array
    {
        return ['id' => $s->id, 'device' => $s->device_label, 'lastActive' => $s->last_active_at->diffForHumans(), 'ip' => $s->ip_address];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}

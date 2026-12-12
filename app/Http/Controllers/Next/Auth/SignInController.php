<?php

namespace App\Http\Controllers\Next\Auth;

use App\Auth\SignIn;
use App\Auth\TwoFactor;
use App\Frontend\Area;
use App\Models\OwnerUser;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Signing in to the ERP and to the owner portal (spec §4.9, §8.7): email and
 * password with account lockout, then the authenticator code for people who
 * use two-factor. Who must set up two-factor, the device limit and idle
 * sign-out are checked after sign-in (RequireTwoFactorByPolicy,
 * RequireOwnerTwoFactor, EnforceSessionSecurity).
 */
final class SignInController
{
    /** Who passed the password and still owes the code: user id, "keep me signed in", and when. */
    public const PENDING = 'zanix.sign_in.pending';

    /** How long the code step waits after the password. */
    private const PENDING_SECONDS = 600;

    public function show(Request $request): Response|RedirectResponse
    {
        $area = Area::of($request);
        if (Auth::guard($area->guard())->check()) {
            return redirect()->to($area->base());
        }

        return Inertia::render('SignIn', [
            'title' => $area === Area::Owner ? __('Zanix owner portal') : null,
            'signedOut' => $request->session()->get('zanix.signed_out'),
            'action' => $area->url('login'),
        ]);
    }

    public function store(Request $request, SignIn $signIn, TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ], [], ['email' => __('email'), 'password' => __('password')]);

        $area = Area::of($request);
        $model = self::model($area);
        /** @var User|OwnerUser $user */
        $user = $signIn->check($area->guard(), $data['email'], $data['password'], fn ($u) => $u instanceof $model && $u->is_active);
        $remember = (bool) ($data['remember'] ?? false);

        if ($twoFactor->enabled($user)) {
            $request->session()->put(self::PENDING, ['area' => $area->value, 'id' => $user->id, 'remember' => $remember, 'at' => now()->timestamp]);

            return redirect()->to($area->url('login/code'));
        }

        return $this->signIn($request, $user, $remember);
    }

    public function code(Request $request): Response|RedirectResponse
    {
        $area = Area::of($request);
        if (! $this->pending($request)) {
            return redirect()->to($area->url('login'));
        }

        return Inertia::render('SignInCode', ['action' => $area->url('login/code'), 'backUrl' => $area->url('login')]);
    }

    public function verify(Request $request, SignIn $signIn, TwoFactor $twoFactor): RedirectResponse
    {
        $area = Area::of($request);
        $user = $this->pending($request);
        if (! $user) {
            return redirect()->to($area->url('login'))->with('zanix.signed_out', __('Signing in took too long. Type your email and password again.'));
        }

        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'recovery_code' => ['nullable', 'string', 'max:50']]);
        $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';
        $signIn->ensureNotLocked($user->email, $field);

        $ok = $field === 'recovery_code'
            ? $twoFactor->useRecoveryCode($user, (string) $data['recovery_code'])
            : $twoFactor->verify($user, (string) ($data['code'] ?? ''));

        if (! $ok) {
            // Wrong codes count towards the same lockout as wrong passwords.
            $signIn->recordFailure($area->guard(), $user->email);

            throw ValidationException::withMessages([$field => $field === 'code'
                ? __('That code didn\'t work. Type the 6-digit code your authenticator app shows now, or use a recovery code.')
                : __('That recovery code didn\'t work. Each recovery code works once; check it and try again.')]);
        }

        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];

        return $this->signIn($request, $user, $remember);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $area = Area::of($request);
        Auth::guard($area->guard())->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to($area->url('login'));
    }

    private function signIn(Request $request, User|OwnerUser $user, bool $remember): RedirectResponse
    {
        $area = Area::of($request);
        $request->session()->forget(self::PENDING);
        Auth::guard($area->guard())->login($user, $remember);
        app(SignIn::class)->succeeded($user->email);
        $request->session()->regenerate();

        return redirect()->intended($area->base());
    }

    /** @return class-string<User|OwnerUser> */
    private static function model(Area $area): string
    {
        return $area === Area::Owner ? OwnerUser::class : User::class;
    }

    private function pending(Request $request): User|OwnerUser|null
    {
        $area = Area::of($request);
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || ($pending['area'] ?? null) !== $area->value || now()->timestamp - (int) $pending['at'] > self::PENDING_SECONDS) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        $user = self::model($area)::query()->whereKey($pending['id'])->where('is_active', true)->first();

        return $user && app(TwoFactor::class)->enabled($user) ? $user : null;
    }
}

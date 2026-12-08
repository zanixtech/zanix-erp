<?php

namespace App\Http\Controllers\Next\Auth;

use App\Auth\SignIn;
use App\Auth\TwoFactor;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Signing in to the ERP (spec §4.9): email and password with account lockout,
 * then the authenticator code for people who use two-factor. Who must set up
 * two-factor, the device limit and idle sign-out are checked after sign-in
 * (RequireTwoFactorByPolicy, EnforceSessionSecurity).
 */
final class SignInController
{
    /** Who passed the password and still owes the code: user id, "keep me signed in", and when. */
    public const PENDING = 'zanix.sign_in.pending';

    /** How long the code step waits after the password. */
    private const PENDING_SECONDS = 600;

    public function show(Request $request): Response|RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->to('/next');
        }

        return Inertia::render('SignIn', ['signedOut' => $request->session()->get('zanix.signed_out')]);
    }

    public function store(Request $request, SignIn $signIn, TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ], [], ['email' => __('email'), 'password' => __('password')]);

        /** @var User $user */
        $user = $signIn->check('web', $data['email'], $data['password'], fn ($u) => $u instanceof User && $u->is_active);
        $remember = (bool) ($data['remember'] ?? false);

        if ($twoFactor->enabled($user)) {
            $request->session()->put(self::PENDING, ['id' => $user->id, 'remember' => $remember, 'at' => now()->timestamp]);

            return redirect()->to('/next/login/code');
        }

        return $this->signIn($request, $user, $remember);
    }

    public function code(Request $request): Response|RedirectResponse
    {
        if (! $this->pending($request)) {
            return redirect()->to('/next/login');
        }

        return Inertia::render('SignInCode');
    }

    public function verify(Request $request, SignIn $signIn, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->pending($request);
        if (! $user) {
            return redirect()->to('/next/login')->with('zanix.signed_out', __('Signing in took too long. Type your email and password again.'));
        }

        $data = $request->validate(['code' => ['nullable', 'string', 'max:20'], 'recovery_code' => ['nullable', 'string', 'max:50']]);
        $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';
        $signIn->ensureNotLocked($user->email, $field);

        $ok = $field === 'recovery_code'
            ? $twoFactor->useRecoveryCode($user, (string) $data['recovery_code'])
            : $twoFactor->verify($user, (string) ($data['code'] ?? ''));

        if (! $ok) {
            // Wrong codes count towards the same lockout as wrong passwords.
            $signIn->recordFailure('web', $user->email);

            throw ValidationException::withMessages([$field => $field === 'code'
                ? __('That code didn\'t work. Type the 6-digit code your authenticator app shows now, or use a recovery code.')
                : __('That recovery code didn\'t work. Each recovery code works once; check it and try again.')]);
        }

        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];

        return $this->signIn($request, $user, $remember);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to('/next/login');
    }

    private function signIn(Request $request, User $user, bool $remember): RedirectResponse
    {
        $request->session()->forget(self::PENDING);
        Auth::guard('web')->login($user, $remember);
        app(SignIn::class)->succeeded($user->email);
        $request->session()->regenerate();

        return redirect()->intended('/next');
    }

    private function pending(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || now()->timestamp - (int) $pending['at'] > self::PENDING_SECONDS) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        $user = User::query()->whereKey($pending['id'])->where('is_active', true)->first();

        return $user && app(TwoFactor::class)->enabled($user) ? $user : null;
    }
}

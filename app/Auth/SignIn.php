<?php

namespace App\Auth;

use App\Models\User;
use App\Permissions\SecurityLog;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Signing in with account lockout (spec §4.9), the same for every kind of
 * user: 5 wrong passwords for one account lock it for 15 minutes. Staff
 * attempts are written to the company's security log. The Filament sign-in
 * (App\Filament\Auth\Login) uses the same rules until phase 6.
 */
final class SignIn
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_SECONDS = 900;

    /**
     * Signs in on the guard, or throws a ValidationException on $field.
     *
     * @param  Closure(Authenticatable): bool  $allowed  whether the person may use this part of Zanix (active, has a password)
     */
    public function attempt(string $guard, string $email, string $password, bool $remember, Closure $allowed, string $field = 'email'): Authenticatable
    {
        $user = $this->check($guard, $email, $password, $allowed, $field);
        Auth::guard($guard)->login($user, $remember);
        $this->succeeded($email);

        return $user;
    }

    /**
     * Checks the email and password without signing in (a second step, such as
     * the authenticator code, may follow), or throws a ValidationException on $field.
     * Wrong tries are only forgiven (succeeded()) once the person is fully signed in,
     * so a known password doesn't reset the count of wrong codes.
     *
     * @param  Closure(Authenticatable): bool  $allowed
     */
    public function check(string $guard, string $email, string $password, Closure $allowed, string $field = 'email'): Authenticatable
    {
        $email = self::normalise($email);
        $this->ensureNotLocked($email, $field);

        $provider = Auth::guard($guard)->getProvider();
        $user = $provider->retrieveByCredentials(['email' => $email]);

        if (! $user || ! $provider->validateCredentials($user, ['password' => $password]) || ! $allowed($user)) {
            $this->failed($guard, $email, $field);
        }

        $provider->rehashPasswordIfRequired($user, ['password' => $password]);

        return $user;
    }

    public function ensureNotLocked(string $email, string $field = 'email'): void
    {
        $key = self::lockKey($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([$field => __('This account is locked for :minutes more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ])]);
        }
    }

    /** Counts a wrong try (and logs it for staff), then throws the message for $field. */
    public function failed(string $guard, string $email, string $field = 'email'): never
    {
        $this->recordFailure($guard, self::normalise($email));

        throw self::wrongPassword($field);
    }

    public function succeeded(string $email): void
    {
        RateLimiter::clear(self::lockKey($email));
    }

    public static function wrongPassword(string $field = 'email'): ValidationException
    {
        return ValidationException::withMessages([
            $field => __('Wrong email or password. Check both and try again. After :max wrong tries the account is locked for 15 minutes.', ['max' => self::MAX_ATTEMPTS]),
        ]);
    }

    public function recordFailure(string $guard, string $email): void
    {
        $key = self::lockKey($email);
        RateLimiter::hit($key, self::LOCK_SECONDS);

        if ($guard !== 'web' || ! tenancy()->initialized) {
            return; // only company staff have a security log
        }

        $user = User::query()->where('email', $email)->first();
        $log = app(SecurityLog::class);

        $log->record(SecurityLog::LOGIN_FAILED, ['email' => $email], $user);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $log->record(SecurityLog::LOGIN_LOCKED, ['email' => $email, 'minutes' => self::LOCK_SECONDS / 60], $user);
        }
    }

    public static function lockKey(string $email): string
    {
        return 'login-lock:'.(tenant('id') ?? 'owner').':'.sha1(self::normalise($email));
    }

    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }
}

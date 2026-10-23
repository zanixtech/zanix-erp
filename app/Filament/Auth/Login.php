<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Permissions\SecurityLog;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in with account lockout (spec §4.9): 5 wrong passwords for one
 * account lock it for 15 minutes, on top of Filament's per-IP limit.
 * Every attempt is written to the tenant's security log.
 */
class Login extends FilamentLogin
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_SECONDS = 900;

    public function authenticate(): ?LoginResponse
    {
        $key = $this->lockKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['data.email' => __('This account is locked for :minutes more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ])]);
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            if (array_key_exists('data.email', $e->errors())) {
                $this->recordFailure($key);
            }

            throw $e;
        }

        if ($response) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.email' => __('Wrong email or password. Check both and try again. After :max wrong tries the account is locked for 15 minutes.', ['max' => self::MAX_ATTEMPTS]),
        ]);
    }

    private function recordFailure(string $key): void
    {
        RateLimiter::hit($key, self::LOCK_SECONDS);

        if (! tenancy()->initialized) {
            return; // the owner portal has no tenant security log
        }

        $email = $this->email();
        $user = User::query()->where('email', $email)->first();
        $log = app(SecurityLog::class);

        $log->record(SecurityLog::LOGIN_FAILED, ['email' => $email], $user);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $log->record(SecurityLog::LOGIN_LOCKED, ['email' => $email, 'minutes' => self::LOCK_SECONDS / 60], $user);
        }
    }

    private function lockKey(): string
    {
        return 'login-lock:'.(tenant('id') ?? 'owner').':'.sha1($this->email());
    }

    private function email(): string
    {
        return strtolower(trim((string) ($this->data['email'] ?? '')));
    }
}

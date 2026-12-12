<?php

namespace App\Filament\Auth;

use App\Auth\SignIn;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in with account lockout (spec §4.9) on the Filament panels: the same
 * rules as the React sign-in (App\Auth\SignIn), on top of Filament's per-IP
 * limit. Every staff attempt is written to the company's security log.
 */
class Login extends FilamentLogin
{
    public const MAX_ATTEMPTS = SignIn::MAX_ATTEMPTS;

    public const LOCK_SECONDS = SignIn::LOCK_SECONDS;

    public function authenticate(): ?LoginResponse
    {
        $signIn = app(SignIn::class);
        $signIn->ensureNotLocked($this->email(), 'data.email');

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            if (array_key_exists('data.email', $e->errors())) {
                $signIn->recordFailure(Filament::getAuthGuard(), $this->email());
            }

            throw $e;
        }

        if ($response) {
            $signIn->succeeded($this->email());
        }

        return $response;
    }

    protected function throwFailureValidationException(): never
    {
        throw SignIn::wrongPassword('data.email');
    }

    private function email(): string
    {
        return SignIn::normalise((string) ($this->data['email'] ?? ''));
    }
}

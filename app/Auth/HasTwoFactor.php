<?php

namespace App\Auth;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use SensitiveParameter;

/**
 * Two-factor data on a person (ERP staff, Zanix staff), used by TwoFactor.
 * Columns, casts and method names are the ones Filament's
 * InteractsWithAppAuthentication(Recovery) used, so stored secrets and
 * recovery codes keep working: the secret is encrypted, the recovery codes
 * an encrypted array of Hash::make()d codes. Both are hidden.
 *
 * @property ?string $app_authentication_secret
 * @property ?array<string> $app_authentication_recovery_codes
 *
 * @mixin Model
 */
trait HasTwoFactor
{
    protected function initializeHasTwoFactor(): void
    {
        $this->mergeCasts([
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
        ]);

        $this->mergeHidden(['app_authentication_secret', 'app_authentication_recovery_codes']);
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->app_authentication_secret = $secret;
        $this->save();
    }

    /** The name shown in the authenticator app beside the brand. */
    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /** @return ?array<string> hashed codes */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /** @param  ?array<string>  $codes  hashed codes */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        $this->app_authentication_recovery_codes = $codes;

        if (! $this->save()) {
            throw new RuntimeException('Failed to save the two-factor recovery codes.');
        }
    }
}

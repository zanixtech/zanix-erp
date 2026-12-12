<?php

namespace App\Auth;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FAQRCode\Google2FA;
use SensitiveParameter;

/**
 * Two-factor sign-in with an authenticator app (spec §4.9): a secret kept
 * encrypted on the user, 6-digit codes that can't be used twice, and 8
 * one-time recovery codes kept hashed. The React screens use only this
 * class. It stores and checks codes exactly as Filament's AppAuthentication
 * did, so everyone's existing setup keeps working; phase 6 replaces the
 * Filament class underneath without touching the callers.
 */
final class TwoFactor
{
    public const BRAND = 'Zanix ERP';

    public function enabled(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function newSecret(): string
    {
        return $this->app()->generateSecret();
    }

    /** The QR code to scan, as a data: URI. */
    public function qrCode(User $user, #[SensitiveParameter] string $secret): string
    {
        $qr = app(Google2FA::class)->getQRCodeInline(self::BRAND, $user->getAppAuthenticationHolderName(), $secret);

        return str_starts_with($qr, 'data:') ? $qr : 'data:image/svg+xml;base64,'.base64_encode($qr);
    }

    /** A code from the app, for the user's secret or a new one being set up. Each code works once. */
    public function verify(User $user, #[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null): bool
    {
        $secret ??= $user->getAppAuthenticationSecret();
        $code = preg_replace('/\s+/', '', $code) ?? '';

        return filled($secret) && preg_match('/^\d{6}$/', $code) === 1 && $this->app()->verifyCode($code, $secret, shouldPreventCodeReuse: true);
    }

    /** A recovery code, used up when it matches. */
    public function useRecoveryCode(User $user, #[SensitiveParameter] string $code): bool
    {
        $code = trim($code);

        return $code !== '' && filled($user->getAppAuthenticationRecoveryCodes()) && $this->app()->verifyRecoveryCode($code, $user);
    }

    public function recoveryCodesLeft(User $user): int
    {
        return count($user->getAppAuthenticationRecoveryCodes() ?? []);
    }

    /**
     * Turns two-factor on with a confirmed secret.
     *
     * @return list<string> the recovery codes, shown once
     */
    public function enable(User $user, #[SensitiveParameter] string $secret): array
    {
        return DB::transaction(function () use ($user, $secret) {
            $this->app()->saveSecret($user, $secret);

            return $this->newRecoveryCodes($user);
        });
    }

    /** @return list<string> new recovery codes, shown once; the old ones stop working */
    public function newRecoveryCodes(User $user): array
    {
        $codes = array_values($this->app()->generateRecoveryCodes());
        $this->app()->saveRecoveryCodes($user, $codes);

        return $codes;
    }

    public function disable(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->app()->saveSecret($user, null);
            $this->app()->saveRecoveryCodes($user, null);
        });
    }

    private function app(): AppAuthentication
    {
        return AppAuthentication::make()->recoverable()->brandName(self::BRAND);
    }
}

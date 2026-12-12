<?php

namespace App\Auth;

use App\Models\OwnerUser;
use App\Models\User;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use PragmaRX\Google2FAQRCode\Google2FA;
use SensitiveParameter;

/**
 * Two-factor sign-in with an authenticator app (spec §4.9): a secret kept
 * encrypted on the person (ERP staff or Zanix staff), 6-digit codes that can't be used twice, and 8
 * one-time recovery codes kept hashed. The React screens use only this
 * class.
 *
 * It used to sit on Filament's AppAuthentication and now does the same work
 * itself, the same way (secret length, code window, recovery-code format and
 * hashing, cache keys and locks), so everyone's existing setup keeps working.
 * The data lives on the person through HasTwoFactor.
 */
final class TwoFactor
{
    public const BRAND = 'Zanix ERP';

    public const OWNER_BRAND = 'Zanix Owner Portal';

    /** Codes are accepted this many 30-second steps before and after now (4 minutes each way), as with Filament. */
    public const CODE_WINDOW = 8;

    public const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function enabled(User|OwnerUser $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(16);
    }

    /** The QR code to scan, as a data: URI. */
    public function qrCode(User|OwnerUser $user, #[SensitiveParameter] string $secret): string
    {
        $qr = $this->google2fa->getQRCodeInline($user instanceof OwnerUser ? self::OWNER_BRAND : self::BRAND, $user->getAppAuthenticationHolderName(), $secret);

        // bacon/bacon-qr-code without imagick gives bare SVG markup; chillerlan already gives a data: URI.
        return str_starts_with($qr, 'data:') ? $qr : 'data:image/svg+xml;base64,'.base64_encode($qr);
    }

    /** A code from the app, for the user's secret or a new one being set up. Each code works once. */
    public function verify(User|OwnerUser $user, #[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null): bool
    {
        $secret ??= $user->getAppAuthenticationSecret();
        $code = preg_replace('/\s+/', '', $code) ?? '';

        return filled($secret) && preg_match('/^\d{6}$/', $code) === 1 && $this->verifyCode($code, $secret);
    }

    /** A recovery code, used up when it matches. */
    public function useRecoveryCode(User|OwnerUser $user, #[SensitiveParameter] string $code): bool
    {
        $code = trim($code);

        return $code !== '' && filled($user->getAppAuthenticationRecoveryCodes()) && $this->verifyRecoveryCode($code, $user);
    }

    public function recoveryCodesLeft(User|OwnerUser $user): int
    {
        return count($user->getAppAuthenticationRecoveryCodes() ?? []);
    }

    /**
     * Turns two-factor on with a confirmed secret.
     *
     * @return list<string> the recovery codes, shown once
     */
    public function enable(User|OwnerUser $user, #[SensitiveParameter] string $secret): array
    {
        return $user->getConnection()->transaction(function () use ($user, $secret) {
            $user->saveAppAuthenticationSecret($secret);

            return $this->newRecoveryCodes($user);
        });
    }

    /** @return list<string> new recovery codes, shown once; the old ones stop working */
    public function newRecoveryCodes(User|OwnerUser $user): array
    {
        $codes = Collection::times(self::RECOVERY_CODE_COUNT, fn (): string => Str::random(10).'-'.Str::random(10))->all();
        $user->saveAppAuthenticationRecoveryCodes(array_map(fn (#[SensitiveParameter] string $code): string => Hash::make($code), $codes));

        return $codes;
    }

    public function disable(User|OwnerUser $user): void
    {
        $user->getConnection()->transaction(function () use ($user) {
            $user->saveAppAuthenticationSecret(null);
            $user->saveAppAuthenticationRecoveryCodes(null);
        });
    }

    /**
     * Checks a code and, once accepted, refuses it and every earlier one
     * (RFC 6238): the cache keeps the time step of the last accepted code per
     * secret, so the key leaves the code itself out.
     *
     * The keys still say "filament" on purpose: they are the keys Filament's
     * AppAuthentication used (its current one and its legacy one), so a code
     * used just before the release that removed Filament can't be used again after it.
     */
    private function verifyCode(#[SensitiveParameter] string $code, #[SensitiveParameter] string $secret): bool
    {
        $cacheKey = 'filament:auth:app_authentication:code:'.hash('sha256', $secret);
        $legacyCacheKey = 'filament.app_authentication_codes.'.md5($secret);
        $cache = $this->cache();

        return $this->withLock($cache, "{$cacheKey}:lock", function (?Lock $lock) use ($cache, $cacheKey, $legacyCacheKey, $code, $secret): bool {
            $last = $this->lastAcceptedStep($cache, $cacheKey, $legacyCacheKey);

            if ($last === false) {
                return false;
            }

            // With a starting step, verifyKeyNewer() returns the matched step instead of true.
            $last ??= $this->google2fa->getTimestamp() - self::CODE_WINDOW - 1;
            $step = $this->google2fa->verifyKeyNewer($secret, $code, $last, self::CODE_WINDOW);

            if ($step === false) {
                return false;
            }

            $last = $this->lastAcceptedStep($cache, $cacheKey, $legacyCacheKey);

            if ($last === false || ($last !== null && $step <= $last) || ($lock !== null && ! $lock->isOwnedByCurrentProcess())) {
                return false;
            }

            // Both keys, as Filament wrote them, so anything still reading either one refuses the code.
            return $cache->forever($legacyCacheKey, $step) && $cache->forever($cacheKey, $step);
        });
    }

    /** The newest accepted time step under either key; false when the cache holds something unexpected. */
    private function lastAcceptedStep(Repository $cache, string $cacheKey, string $legacyCacheKey): int|false|null
    {
        $last = null;

        foreach ([$cacheKey, $legacyCacheKey] as $key) {
            $step = $cache->get($key);

            if (is_string($step) && ctype_digit($step)) {
                $step = (int) $step;
            }

            if ($step === null) {
                continue;
            }

            if (! is_int($step)) {
                return false;
            }

            $last = $last === null ? $step : max($last, $step);
        }

        return $last;
    }

    /** Uses up a matching recovery code, under a cache lock and a row lock so two requests can't both use it. */
    private function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, User|OwnerUser $user): bool
    {
        // Filament's lock key (its encode_key_segments of class and id), so requests on either side of the release share it.
        $id = (string) $user->getAuthIdentifier();
        $lockKey = 'filament:auth:app_authentication:recovery_codes:'
            .hash('sha256', strlen($user::class).':'.$user::class.strlen($id).':'.$id).':lock';

        return $this->withLock($this->cache(), $lockKey, fn (?Lock $lock): bool => $user->getConnection()->transaction(function () use ($lock, $user, $recoveryCode): bool {
            /** @var User|OwnerUser|null $locked */
            $locked = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return false;
            }

            $remaining = [];
            $valid = false;

            foreach ($locked->getAppAuthenticationRecoveryCodes() ?? [] as $hashed) {
                if (Hash::check($recoveryCode, $hashed)) {
                    $valid = true;

                    continue;
                }

                $remaining[] = $hashed;
            }

            if (! $valid || ($lock !== null && ! $lock->isOwnedByCurrentProcess())) {
                return false;
            }

            $locked->saveAppAuthenticationRecoveryCodes($remaining);

            return true;
        }));
    }

    private function cache(): Repository
    {
        $cache = Cache::store();

        if (! $cache instanceof Repository) {
            throw new LogicException('Two-factor sign-in needs a Laravel cache repository.');
        }

        return $cache;
    }

    /** @param  Closure(?Lock): bool  $callback */
    private function withLock(Repository $cache, string $name, Closure $callback): bool
    {
        $store = $cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock($name, 60) : null;

        if (! $lock instanceof Lock || is_a($lock, 'Illuminate\Cache\NoLock')) {
            return $callback(null);
        }

        return $lock->block(10, fn (): bool => $callback($lock));
    }
}

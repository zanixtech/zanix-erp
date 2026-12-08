<?php

namespace Tests\Feature\Auth;

use App\Auth\TwoFactor;
use App\Models\OwnerUser;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TenantTestCase;

/** Two-factor sign-in (spec §4.9), on our own code since Filament left; data stored by Filament keeps working. */
class TwoFactorTest extends TenantTestCase
{
    protected bool $cloneDefaultTenant = true;

    private TwoFactor $twoFactor;

    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoFactor = app(TwoFactor::class);
        $this->google2fa = new Google2FA;
    }

    public function test_turning_on_keeps_the_secret_encrypted_and_the_recovery_codes_hashed(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test']);
        $secret = $this->twoFactor->newSecret();
        $this->assertSame(16, strlen($secret));
        $this->assertStringStartsWith('data:image/', $this->twoFactor->qrCode($owner, $secret));

        $codes = $this->twoFactor->enable($owner, $secret);

        $this->assertCount(8, $codes);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{10}-[A-Za-z0-9]{10}$/', $codes[0]);
        $row = DB::connection('central')->table('owner_users')->where('id', $owner->id)->first();
        $this->assertSame($secret, Crypt::decryptString($row->app_authentication_secret));
        $stored = json_decode(Crypt::decryptString($row->app_authentication_recovery_codes), true);
        $this->assertCount(8, $stored);
        $this->assertTrue(Hash::check($codes[0], $stored[0]));
        $this->assertArrayNotHasKey('app_authentication_secret', $owner->toArray());
        $this->assertArrayNotHasKey('app_authentication_recovery_codes', $owner->toArray());
        $this->assertTrue($this->twoFactor->enabled($owner->fresh()));

        $this->twoFactor->disable($owner);
        $this->assertFalse($this->twoFactor->enabled($owner->fresh()));
        $this->assertSame(0, $this->twoFactor->recoveryCodesLeft($owner->fresh()));
    }

    public function test_a_code_works_once_and_never_an_earlier_one_after_it(): void
    {
        $owner = OwnerUser::factory()->create();
        $secret = $this->google2fa->generateSecretKey(16);
        $owner->saveAppAuthenticationSecret($secret);
        $now = $this->google2fa->getTimestamp();

        $this->assertFalse($this->twoFactor->verify($owner, '000000x'));
        $this->assertFalse($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now + 20)), 'Outside the window');

        $next = $this->google2fa->oathTotp($secret, $now + 1);
        $this->assertTrue($this->twoFactor->verify($owner, substr($next, 0, 3).' '.substr($next, 3)));
        $this->assertFalse($this->twoFactor->verify($owner, $next), 'The same code again');
        $this->assertFalse($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now)), 'An earlier code');
        $this->assertTrue($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now + 2)));
    }

    public function test_a_code_used_under_filament_cannot_be_used_again(): void
    {
        $owner = OwnerUser::factory()->create();
        $secret = $this->google2fa->generateSecretKey(16);
        $owner->saveAppAuthenticationSecret($secret);
        $now = $this->google2fa->getTimestamp();

        // Filament's legacy key, then its current one.
        Cache::forever('filament.app_authentication_codes.'.md5($secret), $now);
        $this->assertFalse($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now)));

        Cache::forget('filament.app_authentication_codes.'.md5($secret));
        Cache::forever('filament:auth:app_authentication:code:'.hash('sha256', $secret), (string) ($now + 1));
        $this->assertFalse($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now + 1)));

        $this->assertTrue($this->twoFactor->verify($owner, $this->google2fa->oathTotp($secret, $now + 2)));
        $this->assertSame($now + 2, Cache::get('filament.app_authentication_codes.'.md5($secret)), 'Both keys are written');
        $this->assertSame($now + 2, Cache::get('filament:auth:app_authentication:code:'.hash('sha256', $secret)));
    }

    public function test_a_code_for_a_new_secret_being_set_up(): void
    {
        $owner = OwnerUser::factory()->create();
        $secret = $this->twoFactor->newSecret();

        $this->assertTrue($this->twoFactor->verify($owner, $this->google2fa->getCurrentOtp($secret), $secret));
        $this->assertFalse($this->twoFactor->enabled($owner));
    }

    public function test_recovery_codes_stored_by_filament_work_once(): void
    {
        tenancy()->initialize($this->provisionTenant());
        $user = User::query()->firstOrFail();
        // As Filament's traits stored them: an encrypted JSON list of hashes.
        DB::connection('tenant')->table('users')->where('id', $user->id)->update([
            'app_authentication_secret' => Crypt::encryptString($this->google2fa->generateSecretKey(16)),
            'app_authentication_recovery_codes' => Crypt::encryptString(json_encode([Hash::make('aaaaaaaaaa-bbbbbbbbbb'), Hash::make('cccccccccc-dddddddddd')])),
        ]);
        $user = $user->fresh();

        $this->assertTrue($this->twoFactor->enabled($user));
        $this->assertSame(2, $this->twoFactor->recoveryCodesLeft($user));
        $this->assertFalse($this->twoFactor->useRecoveryCode($user, 'wrong'));
        $this->assertFalse($this->twoFactor->useRecoveryCode($user, '   '));
        $this->assertTrue($this->twoFactor->useRecoveryCode($user, ' aaaaaaaaaa-bbbbbbbbbb '));
        $this->assertSame(1, $this->twoFactor->recoveryCodesLeft($user->fresh()));
        $this->assertFalse($this->twoFactor->useRecoveryCode($user->fresh(), 'aaaaaaaaaa-bbbbbbbbbb'), 'Used up');
        $this->assertTrue($this->twoFactor->useRecoveryCode($user->fresh(), 'cccccccccc-dddddddddd'));
        $this->assertSame(0, $this->twoFactor->recoveryCodesLeft($user->fresh()));

        $codes = $this->twoFactor->newRecoveryCodes($user);
        $this->assertTrue($this->twoFactor->useRecoveryCode($user->fresh(), $codes[7]));
        $this->assertSame(7, $this->twoFactor->recoveryCodesLeft($user->fresh()));
    }
}

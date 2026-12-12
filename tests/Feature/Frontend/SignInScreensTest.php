<?php

namespace Tests\Feature\Frontend;

use App\Auth\TwoFactor;
use App\Models\User;
use App\Models\UserSession;
use App\Permissions\UserManager;
use App\Security\SecuritySettings;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Signing in and out, your profile and two-factor sign-in on the React screens (spec §3, §4.9). */
class SignInScreensTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_staff_sign_in_and_out(): void
    {
        auth()->logout();

        $this->get(self::APP.'/next')->assertRedirect(self::APP.'/next/login');
        $this->get(self::APP.'/next/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('SignIn')->where('signedOut', null));
        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->post(self::APP.'/next/login', ['email' => ' Clerk@Acme.test ', 'password' => 'secret-secret-1'])->assertRedirect('/next');
        $this->assertAuthenticatedAs($this->clerk, 'web');
        $this->get(self::APP.'/next/login')->assertRedirect('/next');
        $session = UserSession::query()->where('user_id', $this->clerk->id)->sole();

        $this->post(self::APP.'/next/logout')->assertRedirect('/next/login');
        $this->assertGuest('web');
        $this->assertSame('signed_out', $session->fresh()->revoked_reason);
    }

    public function test_a_disabled_user_cannot_sign_in(): void
    {
        auth()->logout();
        $this->clerk->forceFill(['is_active' => false])->save();

        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_why_you_were_signed_out_shows_on_the_sign_in_page(): void
    {
        auth()->logout();

        $this->withSession(['zanix.signed_out' => 'This device was signed out from your account. Sign in again to continue.'])
            ->get(self::APP.'/next/login')
            ->assertInertia(fn (Assert $page) => $page->where('signedOut', 'This device was signed out from your account. Sign in again to continue.'));
    }

    public function test_the_code_step_takes_a_recovery_code_once_and_counts_wrong_codes(): void
    {
        auth()->logout();
        $twoFactor = app(TwoFactor::class);
        $codes = $twoFactor->enable($this->clerk, (new Google2FA)->generateSecretKey());

        $this->get(self::APP.'/next/login/code')->assertRedirect('/next/login');
        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])->assertRedirect('/next/login/code');
        $this->get(self::APP.'/next/login/code')->assertOk()->assertInertia(fn (Assert $page) => $page->component('SignInCode'));

        $this->post(self::APP.'/next/login/code', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(self::APP.'/next/login/code', ['recovery_code' => 'not-a-code'])->assertSessionHasErrors('recovery_code');
        $this->assertGuest('web');

        $this->post(self::APP.'/next/login/code', ['recovery_code' => $codes[0]])->assertRedirect('/next');
        $this->assertAuthenticatedAs($this->clerk, 'web');
        $this->assertSame(7, $twoFactor->recoveryCodesLeft($this->clerk->fresh()), 'The code is used up');

        // Wrong codes count towards the lockout, like wrong passwords; the right password alone doesn't forgive them.
        $this->post(self::APP.'/next/logout');
        $this->travel(1)->minutes(); // past the per-minute limit on sign-in requests
        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        foreach (range(1, 3) as $try) {
            $this->post(self::APP.'/next/login/code', ['code' => '000000']);
        }
        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])->assertRedirect('/next/login/code');
        foreach (range(1, 2) as $try) {
            $this->post(self::APP.'/next/login/code', ['code' => '000000']);
        }
        $this->post(self::APP.'/next/login/code', ['recovery_code' => $codes[1]])->assertSessionHasErrors(['recovery_code' => 'This account is locked for 15 more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.']);
    }

    public function test_the_code_step_expires(): void
    {
        auth()->logout();
        $secret = (new Google2FA)->generateSecretKey();
        app(TwoFactor::class)->enable($this->clerk, $secret);

        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->travel(11)->minutes();
        $this->post(self::APP.'/next/login/code', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect('/next/login');
        $this->assertGuest('web');
    }

    public function test_people_change_their_name_email_and_password(): void
    {
        $this->actingAs($this->clerk);
        $this->get(self::APP.'/next/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Account/Profile')
            ->where('profile', ['name' => 'Clerk', 'email' => 'clerk@acme.test'])->where('twoFactor', false));

        $this->put(self::APP.'/next/profile', ['name' => 'Clerk Two', 'email' => 'clerk@acme.test'])->assertSessionHasNoErrors();
        $this->assertSame('Clerk Two', $this->clerk->fresh()->name);

        $this->put(self::APP.'/next/profile', ['name' => 'Clerk Two', 'email' => 'new@acme.test'])->assertSessionHasErrors('current_password');
        $this->put(self::APP.'/next/profile', ['name' => 'Clerk Two', 'email' => 'admin@acme.test', 'current_password' => 'secret-secret-1'])->assertSessionHasErrors('email');
        $this->put(self::APP.'/next/profile', ['name' => 'Clerk Two', 'email' => 'clerk@acme.test', 'password' => 'a-new-password-2', 'password_confirmation' => 'a-new-password-2', 'current_password' => 'wrong'])
            ->assertSessionHasErrors(['current_password' => 'That is not your current password.']);

        $this->put(self::APP.'/next/profile', ['name' => 'Clerk Two', 'email' => 'New@Acme.test', 'password' => 'a-new-password-2', 'password_confirmation' => 'a-new-password-2', 'current_password' => 'secret-secret-1'])
            ->assertSessionHasNoErrors();
        $this->clerk->refresh();
        $this->assertSame('new@acme.test', $this->clerk->email);
        $this->assertTrue(Hash::check('a-new-password-2', $this->clerk->password));
        $this->get(self::APP.'/next/profile')->assertOk(); // still signed in on this device
    }

    public function test_people_the_policy_requires_set_up_two_factor_and_go_on(): void
    {
        (new SecuritySettings(twoFactorForAdmins: true))->save();
        $twoFactor = app(TwoFactor::class);

        $this->get(self::APP.'/next/d/company')->assertRedirect(self::APP.'/next/profile/two-factor');
        $setup = [];
        $this->get(self::APP.'/next/profile/two-factor')->assertOk()->assertInertia(function (Assert $page) use (&$setup) {
            $page->component('Account/TwoFactor')->where('enabled', false)->where('required', true);
            $setup = $page->toArray()['props']['setup'];
        });
        $this->assertStringStartsWith('data:image/', $setup['qr']);
        $this->get(self::APP.'/next/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('setup.secret', $setup['secret']), 'The same secret until it is confirmed');

        $this->post(self::APP.'/next/profile/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(self::APP.'/next/profile/two-factor', ['code' => (new Google2FA)->getCurrentOtp($setup['secret'])])->assertSessionHasNoErrors();
        $this->assertTrue($twoFactor->enabled($this->admin->fresh()));

        $this->get(self::APP.'/next/profile/two-factor')->assertInertia(fn (Assert $page) => $page->where('enabled', true)->where('recoveryCodesLeft', 8)
            ->has('recoveryCodes', 8)->where('continueUrl', self::APP.'/next/d/company'));
        $this->get(self::APP.'/next/d/company')->assertOk();
    }

    public function test_new_recovery_codes_and_turning_two_factor_off(): void
    {
        $twoFactor = app(TwoFactor::class);
        $secret = (new Google2FA)->generateSecretKey();
        $old = $twoFactor->enable($this->admin, $secret);
        $this->travel(1)->minutes(); // a fresh code: each one works once

        $this->post(self::APP.'/next/profile/two-factor/recovery-codes', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(self::APP.'/next/profile/two-factor/recovery-codes', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertSessionHasNoErrors();
        $this->assertFalse($twoFactor->useRecoveryCode($this->admin->fresh(), $old[0]), 'The old codes stop working');

        $this->delete(self::APP.'/next/profile/two-factor', ['recovery_code' => $old[1]])->assertSessionHasErrors('recovery_code');
        $new = $twoFactor->newRecoveryCodes($this->admin->fresh());
        $this->delete(self::APP.'/next/profile/two-factor', ['recovery_code' => $new[0]])->assertSessionHasNoErrors();
        $this->assertFalse($twoFactor->enabled($this->admin->fresh()));
    }

    public function test_the_old_addresses_open_the_react_screens(): void
    {
        $this->get(self::APP.'/profile')->assertRedirect('/next/profile');
        $this->get(self::APP.'/multi-factor-authentication/set-up')->assertRedirect('/next/profile/two-factor');
        auth()->logout();
        $this->get(self::APP.'/login')->assertRedirect('/next/login');
        $this->get(self::APP.'/next/d/customer')->assertRedirect(self::APP.'/next/login');
    }
}

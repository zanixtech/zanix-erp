<?php

namespace Tests\Feature\Owner;

use App\Auth\TwoFactor;
use App\Models\OwnerUser;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\TenantTestCase;

/** Zanix staff sign in to the owner portal on the React screens, always with two-factor (spec §4.9, §8.7). */
class OwnerSignInTest extends TenantTestCase
{
    private const OWNER = 'http://zanix.test/next/owner';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_staff_sign_in_then_set_up_two_factor_before_anything_else(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test']);

        $this->get(self::OWNER)->assertRedirect(self::OWNER.'/login');
        $this->get(self::OWNER.'/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('SignIn')
            ->where('title', 'Zanix owner portal')->where('action', '/next/owner/login')->where('area.name', 'owner'));
        $this->post(self::OWNER.'/login', ['email' => 'aga@zanix.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest('owner');

        $this->post(self::OWNER.'/login', ['email' => 'Aga@Zanix.test', 'password' => 'password'])->assertRedirect('/next/owner');
        $this->assertAuthenticatedAs($owner, 'owner');
        $this->assertGuest('web');

        $this->get(self::OWNER.'/profile')->assertRedirect(self::OWNER.'/profile/two-factor');
        $setup = [];
        $this->get(self::OWNER.'/profile/two-factor')->assertOk()->assertInertia(function (Assert $page) use (&$setup) {
            $page->component('Account/TwoFactor')->where('required', true)->where('urls.twoFactor', '/next/owner/profile/two-factor');
            $setup = $page->toArray()['props']['setup'];
        });
        $this->post(self::OWNER.'/profile/two-factor', ['code' => (new Google2FA)->getCurrentOtp($setup['secret'])])->assertSessionHasNoErrors();
        $this->assertTrue(app(TwoFactor::class)->enabled($owner->fresh()));

        $this->get(self::OWNER.'/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Account/Profile')
            ->where('saveUrl', '/next/owner/profile')->where('auth.user.email', 'aga@zanix.test')->where('area.logout', '/next/owner/logout'));

        $this->post(self::OWNER.'/logout')->assertRedirect(self::OWNER.'/login');
        $this->assertGuest('owner');
    }

    public function test_the_code_step_and_the_lockout(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test']);
        $secret = (new Google2FA)->generateSecretKey();
        app(TwoFactor::class)->enable($owner, $secret);

        $this->post(self::OWNER.'/login', ['email' => 'aga@zanix.test', 'password' => 'password'])->assertRedirect(self::OWNER.'/login/code');
        $this->get(self::OWNER.'/login/code')->assertInertia(fn (Assert $page) => $page->component('SignInCode')->where('action', '/next/owner/login/code'));
        $this->assertGuest('owner');
        $this->post(self::OWNER.'/login/code', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect('/next/owner');
        $this->assertAuthenticatedAs($owner, 'owner');

        $this->post(self::OWNER.'/logout');
        $this->travel(1)->minutes();
        foreach (range(1, 5) as $try) {
            $this->post(self::OWNER.'/login', ['email' => 'aga@zanix.test', 'password' => 'wrong-'.$try]);
        }
        $this->travel(1)->minutes();
        $this->post(self::OWNER.'/login', ['email' => 'aga@zanix.test', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'This account is locked for 14 more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.']);
        $this->assertGuest('owner');
    }

    public function test_turned_off_staff_cannot_sign_in_or_stay(): void
    {
        $owner = OwnerUser::factory()->create(['email' => 'aga@zanix.test', 'is_active' => false]);

        $this->post(self::OWNER.'/login', ['email' => 'aga@zanix.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest('owner');

        $this->actingAs($owner, 'owner')->get(self::OWNER.'/profile')->assertForbidden();
    }

    public function test_the_old_addresses_open_the_react_screens(): void
    {
        $this->get('http://zanix.test/owner/login')->assertRedirect('/next/owner/login');
        $this->get('http://zanix.test/owner/profile')->assertRedirect('/next/owner/profile');
        $this->get('http://zanix.test/owner/multi-factor-authentication/set-up')->assertRedirect('/next/owner/profile/two-factor');
        $this->followingRedirects()->get('http://zanix.test/owner')->assertInertia(fn (Assert $page) => $page->component('SignIn')->where('action', '/next/owner/login'));
        $this->get('http://zanix.test/next/owner/login')->assertOk();
        $this->get('http://acme.zanix.test/next/owner/login')->assertNotFound();
    }

    public function test_old_addresses_also_require_two_factor(): void
    {
        $owner = OwnerUser::factory()->create();
        $this->actingAs($owner, 'owner')->followingRedirects()->get('http://zanix.test/owner/number-words')
            ->assertInertia(fn (Assert $page) => $page->component('Account/TwoFactor')->where('required', true));

        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner->fresh(), 'owner')->get('http://zanix.test/owner/number-words')->assertRedirect('http://zanix.test/next/owner/number-words');
        $this->get('http://zanix.test/owner')->assertRedirect('http://zanix.test/next/owner');
    }
}

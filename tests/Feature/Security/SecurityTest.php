<?php

namespace Tests\Feature\Security;

use App\Filament\App\Pages\Security\DeviceLimit;
use App\Filament\App\Pages\Security\MySessions;
use App\Filament\App\Pages\Security\SecuritySettingsPage;
use App\Filament\Auth\Login;
use App\Models\OwnerUser;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\UserSession;
use App\Notifications\NewDeviceSignIn;
use App\Permissions\RoleManager;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use App\Security\SecuritySettings;
use App\Security\SessionTracker;
use App\Security\TwoFactorPolicy;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class SecurityTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        (new SecuritySettings)->save(); // back to defaults: 2FA required for administrators
        $this->clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
    }

    public function test_two_factor_is_required_for_administrators_by_default_and_optionally_for_others(): void
    {
        $policy = app(TwoFactorPolicy::class);

        $this->assertTrue($policy->requiredFor($this->admin));
        $this->assertFalse($policy->requiredFor($this->clerk));

        $role = app(RoleManager::class)->create('Cashier');
        app(UserManager::class)->setRoles($this->clerk, [$role->id]);
        $this->assertTrue($policy->requiredFor($this->clerk, new SecuritySettings(twoFactorRoles: [$role->id])));
        $this->assertTrue($policy->requiredFor($this->clerk, new SecuritySettings(twoFactorForEveryone: true)));
        $this->assertFalse($policy->requiredFor($this->admin, new SecuritySettings(twoFactorForAdmins: false)));
    }

    public function test_users_who_must_use_two_factor_are_sent_to_set_it_up(): void
    {
        $this->get('http://acme.zanix.test/next/d/company')
            ->assertRedirect('http://acme.zanix.test/next/profile/two-factor');

        $this->admin->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->get('http://acme.zanix.test/next/d/company')->assertOk();

        $this->flushSession();
        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next')->assertOk();
    }

    public function test_the_two_factor_secret_is_encrypted_at_rest(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $this->admin->saveAppAuthenticationSecret($secret);

        $stored = \DB::table('users')->where('id', $this->admin->id)->value('app_authentication_secret');
        $this->assertNotSame($secret, $stored);
        $this->assertSame($secret, $this->admin->fresh()->getAppAuthenticationSecret());
    }

    public function test_sign_in_asks_for_the_authenticator_code(): void
    {
        auth()->logout();
        $secret = (new Google2FA)->generateSecretKey();
        $this->admin->saveAppAuthenticationSecret($secret);

        $this->post(self::APP.'/next/login', ['email' => 'admin@acme.test', 'password' => 'correct-horse-battery'])->assertRedirect('/next/login/code');
        $this->assertGuest('web');

        $this->post(self::APP.'/next/login/code', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertSessionHasNoErrors()->assertRedirect('/next');
        $this->assertAuthenticatedAs($this->admin, 'web');
        $this->assertSame(1, UserSession::query()->where('user_id', $this->admin->id)->count());
    }

    public function test_five_wrong_passwords_lock_the_account_for_fifteen_minutes(): void
    {
        auth()->logout();

        for ($i = 0; $i < 5; $i++) {
            $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'wrong'])
                ->assertSessionHasErrors(['email' => 'Wrong email or password. Check both and try again. After 5 wrong tries the account is locked for 15 minutes.']);
        }

        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])
            ->assertSessionHasErrors(['email' => 'This account is locked for 15 more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.']);
        $this->assertGuest('web');

        $this->assertSame(5, SecurityEvent::query()->where('event', SecurityLog::LOGIN_FAILED)->where('subject_user_id', $this->clerk->id)->count());
        $this->assertSame(1, SecurityEvent::query()->where('event', SecurityLog::LOGIN_LOCKED)->count());

        $this->travel(16)->minutes();
        $this->post(self::APP.'/next/login', ['email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->clerk, 'web');
    }

    public function test_the_filament_sign_in_still_locks_the_owner_portal_the_same_way(): void
    {
        tenancy()->end();
        OwnerUser::factory()->create(['email' => 'aga@zanix.test']);
        Filament::setCurrentPanel('owner');

        for ($i = 0; $i < 5; $i++) {
            Livewire::test(Login::class)->fillForm(['email' => 'aga@zanix.test', 'password' => 'wrong'])->call('authenticate')
                ->assertHasErrors(['data.email' => 'Wrong email or password. Check both and try again. After 5 wrong tries the account is locked for 15 minutes.']);
        }

        Livewire::test(Login::class)->fillForm(['email' => 'aga@zanix.test', 'password' => 'password'])->call('authenticate')
            ->assertHasErrors(['data.email' => 'This account is locked for 15 more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.']);
        $this->assertGuest('owner');
    }

    public function test_a_third_device_must_sign_out_another_first(): void
    {
        $this->liveSession($this->clerk, 'Chrome on Windows');
        $phone = $this->liveSession($this->clerk, 'Safari on iPhone');

        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next')
            ->assertRedirect('http://acme.zanix.test/next/device-limit');
        $this->assertSame(UserSession::PENDING, UserSession::query()->latest('id')->first()->status);

        Livewire::test(DeviceLimit::class)
            ->assertSee('Chrome on Windows')
            ->assertSee('Safari on iPhone')
            ->call('signOutDevice', $phone->id);

        $this->assertNotNull($phone->fresh()->revoked_at);
        $this->assertSame(UserSession::ACTIVE, UserSession::query()->latest('id')->first()->status);
        $this->get('http://acme.zanix.test/next')->assertOk();
    }

    public function test_over_the_device_limit_and_without_two_factor_frees_a_slot_first_without_looping(): void
    {
        $this->liveSession($this->admin, 'Chrome on Windows');
        $this->liveSession($this->admin, 'Safari on iPhone');

        $this->get('http://acme.zanix.test/next')->assertRedirect('http://acme.zanix.test/next/device-limit');
        $this->get('http://acme.zanix.test/next/device-limit')->assertOk()->assertInertia(fn ($page) => $page->component('Account/DeviceLimit')->has('sessions', 2)->etc());
        $this->get('http://acme.zanix.test/next/profile/two-factor')->assertRedirect('http://acme.zanix.test/next/device-limit');
    }

    public function test_a_device_signed_out_elsewhere_is_signed_out_on_its_next_request(): void
    {
        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next')->assertOk();
        $session = UserSession::query()->where('user_id', $this->clerk->id)->sole();

        app(SessionTracker::class)->end($session, 'removed');

        $this->get('http://acme.zanix.test/next')->assertRedirect('http://acme.zanix.test/next/login');
        $this->assertGuest('web');
        $this->assertSame('This device was signed out from your account. Sign in again to continue.', session('zanix.signed_out'));
    }

    public function test_idle_sessions_end_after_the_company_timeout_and_the_heartbeat_keeps_them_alive(): void
    {
        (new SecuritySettings(idleTimeoutMinutes: 30))->save();
        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next')->assertOk();

        $this->travel(20)->minutes();
        $this->post('http://acme.zanix.test/zx/heartbeat')->assertNoContent();

        $this->travel(20)->minutes(); // 40 minutes since sign-in, 20 since the heartbeat
        $this->get('http://acme.zanix.test/next')->assertOk();

        $this->travel(31)->minutes();
        $this->get('http://acme.zanix.test/next')->assertRedirect('http://acme.zanix.test/next/login');
        $this->assertSame('You were signed out after 30 minutes without activity. Sign in again to continue.', session('zanix.signed_out'));
        $this->assertSame('idle', UserSession::query()->where('user_id', $this->clerk->id)->value('revoked_reason'));
    }

    public function test_signing_in_from_a_new_device_alerts_the_user(): void
    {
        Notification::fake();
        $tracker = app(SessionTracker::class);

        $tracker->signedIn($this->clerk, $this->requestWithDevice(str_repeat('a', 40), 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0'));
        Notification::assertNothingSent();

        $tracker->signedIn($this->clerk, $this->requestWithDevice(str_repeat('a', 40), 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0'));
        Notification::assertNothingSent();

        $tracker->signedIn($this->clerk, $this->requestWithDevice(str_repeat('b', 40), 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) Safari/604.1'));
        Notification::assertSentTo($this->clerk, NewDeviceSignIn::class);
        $this->assertEquals(['device' => 'Safari on iPhone', 'ip' => '127.0.0.1'], SecurityEvent::query()->where('event', SecurityLog::LOGIN_NEW_DEVICE)->sole()->details);
    }

    public function test_users_see_their_devices_and_sign_out_the_others(): void
    {
        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next')->assertOk();
        $other = $this->liveSession($this->clerk, 'Firefox on Linux');

        Livewire::test(MySessions::class)
            ->assertSee('Firefox on Linux')
            ->assertSee('This device')
            ->callAction('signOutOthers');

        $this->assertSame('removed', $other->fresh()->revoked_reason);
        $this->get('http://acme.zanix.test/next/my-sessions')->assertOk();
    }

    public function test_administrators_change_security_settings_and_it_is_logged(): void
    {
        $this->admin->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());

        Livewire::test(SecuritySettingsPage::class)
            ->fillForm(['two_factor_for_everyone' => true, 'idle_timeout_minutes' => 45])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = SecuritySettings::current();
        $this->assertTrue($settings->twoFactorForEveryone);
        $this->assertSame(45, $settings->idleTimeoutMinutes);
        $this->assertEquals(['two_factor_for_everyone' => true, 'idle_timeout_minutes' => 45],
            SecurityEvent::query()->where('event', SecurityLog::SECURITY_SETTINGS_CHANGED)->sole()->details);

        $this->flushSession();
        $this->actingAs($this->clerk)->get('http://acme.zanix.test/next/settings/security')->assertRedirect('http://acme.zanix.test/next/profile/two-factor');
    }

    public function test_owner_portal_staff_must_use_two_factor(): void
    {
        tenancy()->end();
        $owner = OwnerUser::factory()->create();

        $this->actingAs($owner, 'owner')->get('http://zanix.test/owner')
            ->assertRedirect('http://zanix.test/owner/multi-factor-authentication/set-up');

        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner->fresh(), 'owner')->get('http://zanix.test/owner')->assertOk();
    }

    private function liveSession(User $user, string $label): UserSession
    {
        return UserSession::query()->create([
            'token' => (string) Str::uuid(), 'user_id' => $user->id, 'device_id' => Str::random(40),
            'device_label' => $label, 'ip_address' => '10.0.0.1', 'status' => UserSession::ACTIVE, 'last_active_at' => now(),
        ]);
    }

    private function requestWithDevice(string $deviceId, string $userAgent): Request
    {
        $request = Request::create('http://acme.zanix.test/login', 'POST', [], [SessionTracker::DEVICE_COOKIE => $deviceId], [], ['HTTP_USER_AGENT' => $userAgent, 'REMOTE_ADDR' => '127.0.0.1']);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}

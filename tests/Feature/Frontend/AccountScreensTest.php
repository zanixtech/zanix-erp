<?php

namespace Tests\Feature\Frontend;

use App\Attachments\AttachmentService;
use App\Filament\App\Pages\DataExportPage;
use App\Filament\App\Pages\EmailSettingsPage;
use App\Filament\App\Pages\Security\ApiTokensPage;
use App\Filament\App\Pages\Security\DeviceLimit;
use App\Filament\App\Pages\Security\MySessions;
use App\Filament\App\Pages\SetupPage;
use App\Filament\App\Pages\StoragePage;
use App\Filament\App\Pages\VersionPage;
use App\Jobs\ExportTenantData;
use App\Messaging\EmailSettings;
use App\Models\Attachment;
use App\Models\DocType;
use App\Models\Document;
use App\Models\SecurityEvent;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSession;
use App\Notices\NoticeDisplay;
use App\Permissions\SecurityLog;
use App\Permissions\UserManager;
use App\Security\SecuritySettings;
use App\Setup\SetupWizard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Settings and your own account on the React screens (spec §4.7, §4.8, §4.9, §4.13, §5.1, §6.3, §8.3). */
class AccountScreensTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_administrators_set_how_the_company_sends_email(): void
    {
        $this->assertSame(['own', 'none'], array_column($this->props(self::APP.'/next/settings/email')['modes'], 'value'), 'Zanix\'s email only when it runs one');

        $this->put(self::APP.'/next/settings/email', ['mode' => 'own', 'host' => '', 'port' => '587', 'from_address' => 'not-an-email'])->assertSessionHasErrors(['host', 'from_address']);
        $this->put(self::APP.'/next/settings/email', ['mode' => 'own', 'host' => 'smtp.example.com', 'port' => '587', 'encryption' => 'tls', 'username' => 'shop', 'password' => 'mail-secret', 'from_address' => 'shop@example.com'])
            ->assertSessionHasNoErrors();
        $this->put(self::APP.'/next/settings/email', ['mode' => 'own', 'host' => 'smtp2.example.com', 'port' => '465', 'encryption' => 'ssl', 'username' => 'shop', 'password' => '', 'from_address' => 'shop@example.com'])
            ->assertSessionHasNoErrors();

        $saved = EmailSettings::current();
        $this->assertSame(['smtp2.example.com', 465, 'mail-secret'], [$saved->host, $saved->port, $saved->password], 'An empty password keeps the saved one');
        $props = $this->props(self::APP.'/next/settings/email');
        $this->assertSame('', $props['values']['password'], 'Never sent back to the browser');
        $this->assertTrue($props['hasPassword']);

        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->post(self::APP.'/next/settings/email/test', ['mode' => 'none'])->assertRedirect();
        $this->assertSame('warning', session(NoticeDisplay::SESSION_KEY)[0]['level'], 'Says email isn\'t set up, sends nothing');
    }

    public function test_administrators_change_security_settings_and_it_is_logged(): void
    {
        $this->put(self::APP.'/next/settings/security', ['two_factor_for_admins' => true, 'idle_timeout_minutes' => 2])->assertSessionHasErrors('idle_timeout_minutes');
        $this->put(self::APP.'/next/settings/security', ['two_factor_for_admins' => false, 'two_factor_for_everyone' => false, 'two_factor_roles' => [], 'idle_timeout_minutes' => 45])
            ->assertSessionHasNoErrors();

        $this->assertSame(45, SecuritySettings::current()->idleTimeoutMinutes);
        $this->assertEquals(['idle_timeout_minutes' => 45], SecurityEvent::query()->where('event', SecurityLog::SECURITY_SETTINGS_CHANGED)->sole()->details);
        $this->assertSame('45', $this->props(self::APP.'/next/settings/security')['values']['idle_timeout_minutes']);
    }

    public function test_people_make_api_tokens_see_them_once_and_revoke_them(): void
    {
        $this->post(self::APP.'/next/api-tokens', ['name' => '', 'expires' => '90'])->assertSessionHasErrors('name');
        $this->post(self::APP.'/next/api-tokens', ['name' => 'Online shop', 'expires' => '30'])->assertRedirect();

        $props = $this->props(self::APP.'/next/api-tokens');
        $this->assertStringContainsString('|', $props['newToken'], 'Shown right after it is made');
        $this->assertSame('Online shop', $props['tokens'][0]['name']);
        $this->assertSame(now()->addDays(30)->toDateString(), $props['tokens'][0]['expires']);
        $this->assertNull($this->props(self::APP.'/next/api-tokens')['newToken'], 'Only once');

        $this->delete(self::APP.$props['tokens'][0]['revokeUrl'])->assertRedirect();
        $this->assertSame([], $this->props(self::APP.'/next/api-tokens')['tokens']);
        $this->assertSame(2, SecurityEvent::query()->whereIn('event', [SecurityLog::API_TOKEN_CREATED, SecurityLog::API_TOKEN_REVOKED])->count());

        $other = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1'])->createToken('Theirs');
        $this->delete(self::APP.'/next/api-tokens/'.$other->accessToken->id)->assertNotFound();
        $this->assertSame('Account/ApiDocs', $this->pageName(self::APP.'/next/api-docs'));
    }

    public function test_managers_set_their_approval_pin(): void
    {
        $this->admin->forceFill(['password' => 'my-password-1'])->save();

        $this->post(self::APP.'/next/approval-pin', ['password' => 'wrong', 'pin' => '1234', 'pin_confirmation' => '1234'])->assertSessionHasErrors(['password' => 'That isn\'t your password.']);
        $this->post(self::APP.'/next/approval-pin', ['password' => 'my-password-1', 'pin' => '12', 'pin_confirmation' => '13'])
            ->assertSessionHasErrors(['pin' => 'The PIN is 4 to 8 digits.', 'pin_confirmation' => 'The two PINs are different.']);
        $this->post(self::APP.'/next/approval-pin', ['password' => 'my-password-1', 'pin' => '2468', 'pin_confirmation' => '2468'])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('2468', $this->admin->refresh()->approval_pin));
        $this->assertContains('pin', array_column($this->props(self::APP.'/next')['auth']['user']['menu'], 'key'));
    }

    public function test_people_without_approval_rights_have_no_pin_page(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next/approval-pin')->assertForbidden();
        $this->assertNotContains('pin', array_column($this->props(self::APP.'/next')['auth']['user']['menu'], 'key'));
    }

    public function test_people_see_their_devices_and_sign_out_the_others(): void
    {
        $this->get(self::APP.'/next')->assertOk(); // this device
        $firefox = $this->liveSession($this->admin, 'Firefox on Linux');
        $phone = $this->liveSession($this->admin, 'Safari on iPhone');

        $sessions = $this->props(self::APP.'/next/my-sessions')['sessions'];
        $this->assertCount(3, $sessions);
        $mine = collect($sessions)->firstWhere('current', true);
        $this->assertNull($mine['signOutUrl'], 'Not this device');
        $this->delete(self::APP."/next/my-sessions/{$mine['id']}")->assertStatus(422);

        $this->delete(self::APP."/next/my-sessions/{$firefox->id}")->assertRedirect();
        $this->assertSame('removed', $firefox->fresh()->revoked_reason);
        $this->delete(self::APP.'/next/my-sessions')->assertRedirect();
        $this->assertNotNull($phone->fresh()->revoked_at);
        $this->assertCount(1, $this->props(self::APP.'/next/my-sessions')['sessions']);
    }

    public function test_over_the_device_limit_signing_out_another_device_lets_you_in(): void
    {
        $this->liveSession($this->admin, 'Chrome on Windows');
        $phone = $this->liveSession($this->admin, 'Safari on iPhone');

        $this->get(self::APP.'/next/settings/email')->assertRedirect(self::APP.'/next/device-limit');
        $this->assertSame(['Chrome on Windows', 'Safari on iPhone'], array_column($this->props(self::APP.'/next/device-limit')['sessions'], 'device'));
        $this->delete(self::APP."/next/device-limit/{$phone->id}")->assertRedirect('/next');

        $this->assertSame(UserSession::ACTIVE, UserSession::query()->latest('id')->first()->status);
        $this->get(self::APP.'/next/device-limit')->assertRedirect('/next');
    }

    public function test_telegram_alerts_connect_and_disconnect(): void
    {
        $this->assertFalse($this->props(self::APP.'/next/telegram')['available']);
        $this->post(self::APP.'/next/telegram')->assertNotFound();

        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);
        $this->post(self::APP.'/next/telegram')->assertRedirect();
        $props = $this->props(self::APP.'/next/telegram');
        $this->assertSame('@ZanixBot', $props['botName']);
        $this->assertStringStartsWith('https://t.me/ZanixBot?start=', $props['botUrl']);
        $this->assertContains('telegram', array_column($props['auth']['user']['menu'], 'key'));

        $this->admin->forceFill(['telegram_chat_id' => '777'])->save();
        $this->delete(self::APP.'/next/telegram')->assertRedirect();
        $this->assertNull($this->admin->refresh()->telegram_chat_id);
    }

    public function test_everyone_sees_the_version_and_checks_for_updates(): void
    {
        $props = $this->props(self::APP.'/next/zanix-version');
        $this->assertNull($props['pending']);
        $this->assertNull($props['update'], 'No prompt over this page');

        session(['zanix_update_later' => '1.1.0']);
        $this->post(self::APP.'/next/zanix-version/check')->assertRedirect();
        $this->assertNull(session('zanix_update_later'), '"Later" no longer hides the prompt');
        $this->assertStringStartsWith('Zanix is up to date', session(NoticeDisplay::SESSION_KEY)[0]['title']);
    }

    public function test_administrators_see_storage_and_remove_files(): void
    {
        $company = Document::for(DocType::named('company'))->newQuery()->findOrFail($this->company->id);
        app(AttachmentService::class)->store($company, UploadedFile::fake()->create('big.pdf', 2048, 'application/pdf'), $this->admin);
        $small = app(AttachmentService::class)->store($company, UploadedFile::fake()->create('small.pdf', 1, 'application/pdf'), $this->admin);

        $props = $this->props(self::APP.'/next/settings/storage');
        $this->assertStringStartsWith('2 MB of 1 GB used', $props['usage']);
        $this->assertSame(['big.pdf', 'small.pdf'], array_column($props['files']['rows'], 'name'), 'Largest first');
        $this->assertSame('Company · Acme Trading', $props['files']['rows'][0]['record']);
        $this->assertSame(['small.pdf'], array_column($this->props(self::APP.'/next/settings/storage?search=SMA')['files']['rows'], 'name'));

        $this->delete(self::APP."/next/settings/storage/{$small->id}")->assertRedirect();
        $this->assertNull(Attachment::query()->find($small->id));
    }

    public function test_administrators_prepare_a_data_export_in_the_background(): void
    {
        Queue::fake();
        $this->assertSame([], $this->props(self::APP.'/next/settings/export')['exports']);
        $this->post(self::APP.'/next/settings/export')->assertRedirect();
        Queue::assertPushed(ExportTenantData::class, fn ($job) => $job->tenantId === $this->tenant->id && $job->userId === $this->admin->id);
    }

    public function test_a_new_customer_finishes_setup_on_the_react_screen(): void
    {
        Setting::put(SetupWizard::PENDING, true);
        $props = $this->props(self::APP.'/next/setup');
        $this->assertSame([['partner_name' => $this->admin->name, 'share_percent' => 100]], $props['values']['owners']);
        $this->assertSame([], $props['banners'], 'The page says it already');

        $this->postJson(self::APP.'/next/setup/owners', ['owners' => [['partner_name' => 'Rebin', 'share_percent' => 60]]])->assertUnprocessable()
            ->assertJsonPath('errors.owners.0', 'The owners\' shares add up to 60%. They must add up to exactly 100%; for two equal owners enter 50 and 50.');
        $this->postJson(self::APP.'/next/setup/owners', ['owners' => [['partner_name' => 'Rebin', 'share_percent' => 60], ['partner_name' => 'Hawre', 'share_percent' => 40]]])->assertOk();

        $this->post(self::APP.'/next/setup', ['name' => 'Acme Trading LLC', 'tax_id' => '123', 'taxes_enabled' => false, 'currency_id' => $this->company->default_currency_id,
            'stock_valuation_method' => 'FIFO', 'owners' => [['partner_name' => 'Rebin', 'share_percent' => 60], ['partner_name' => 'Hawre', 'share_percent' => 40]], 'sample_data' => true])
            ->assertRedirect('/next');

        $this->assertFalse(SetupWizard::pending());
        $this->assertSame('Acme Trading LLC', $this->company->refresh()->name);
        $this->assertFalse($this->props(self::APP.'/next/setup')['pending'], 'Now the place to delete the sample data');
        $this->delete(self::APP.'/next/setup/sample-data')->assertRedirect('/next');
        $this->get(self::APP.'/next/setup')->assertForbidden();
    }

    public function test_settings_are_for_administrators_and_the_old_addresses_lead_to_react(): void
    {
        $this->get(self::APP.'/settings/email')->assertRedirect('/next/settings/email');
        $this->get(self::APP.'/zanix-version')->assertRedirect('/next/zanix-version');
        $this->assertSame(self::APP.'/next/settings/email', EmailSettingsPage::getUrl());
        $this->assertSame(self::APP.'/next/settings/storage', StoragePage::getUrl());
        $this->assertSame(self::APP.'/next/settings/export', DataExportPage::getUrl());
        $this->assertSame(self::APP.'/next/api-tokens', ApiTokensPage::getUrl());
        $this->assertSame(self::APP.'/next/my-sessions', MySessions::getUrl());
        $this->assertSame(self::APP.'/next/device-limit', DeviceLimit::getUrl());
        $this->assertSame(self::APP.'/next/zanix-version', VersionPage::getUrl());
        $this->assertSame(self::APP.'/next/setup', SetupPage::getUrl());
        $this->assertSame(['api', 'pin', 'sessions', 'version'], array_column($this->props(self::APP.'/next')['auth']['user']['menu'], 'key'));
    }

    public function test_people_who_are_not_administrators_cannot_open_company_settings(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        foreach (['settings/email', 'settings/security', 'settings/storage', 'settings/export'] as $page) {
            $this->get(self::APP."/next/{$page}")->assertForbidden();
        }
        $this->get(self::APP.'/next/zanix-version')->assertOk();
        $this->get(self::APP.'/next/api-tokens')->assertOk();
    }

    private function liveSession(User $user, string $label): UserSession
    {
        return UserSession::query()->create([
            'token' => (string) Str::uuid(), 'user_id' => $user->id, 'device_id' => Str::random(40),
            'device_label' => $label, 'ip_address' => '10.0.0.1', 'status' => UserSession::ACTIVE, 'last_active_at' => now(),
        ]);
    }

    private function pageName(string $url): string
    {
        $name = '';
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$name) {
            $name = $page->toArray()['component'];
        });

        return $name;
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}

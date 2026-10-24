<?php

namespace Tests\Feature\Messaging;

use App\Audit\AuditTrail;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\EmailSettingsPage;
use App\Filament\App\Pages\Security\TelegramPage;
use App\Jobs\SendDocumentEmail;
use App\Mail\DocumentMail;
use App\Messaging\EmailNotConfigured;
use App\Messaging\EmailSettings;
use App\Messaging\TelegramBot;
use App\Messaging\TenantMailer;
use App\Models\DocType;
use App\Models\Document;
use App\Models\Setting;
use App\Models\UserSession;
use App\Notifications\NewDeviceSignIn;
use App\Printing\PrintRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class MessagingTest extends MetadataTestCase
{
    private Document $companyDoc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyDoc = Document::for(DocType::named('company'))->newQuery()->findOrFail($this->company->id);
    }

    public function test_without_email_settings_nothing_is_sent_and_people_are_told_why(): void
    {
        $this->expectException(EmailNotConfigured::class);
        $this->expectExceptionMessage('Email isn\'t set up for this company, so nothing was sent. An administrator can set it up under Settings → Email.');

        app(TenantMailer::class)->mailer();
    }

    public function test_the_platform_email_is_used_only_when_chosen(): void
    {
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();

        try {
            app(TenantMailer::class)->mailer();
            $this->fail('Zanix email is switched off, so choosing it must not send.');
        } catch (EmailNotConfigured) {
        }

        config(['zanix.platform_email' => true]);

        $this->assertSame(app('mail.manager')->mailer(config('mail.default')), app(TenantMailer::class)->mailer());
    }

    public function test_the_companys_own_account_is_used_with_its_sender_and_an_encrypted_password(): void
    {
        (new EmailSettings(mode: EmailSettings::OWN, host: 'smtp.acme.example', port: 465, encryption: 'ssl', username: 'billing', password: 's3cret!', fromAddress: 'billing@acme.example', fromName: 'Acme Billing'))->save();

        $stored = Setting::get(EmailSettings::KEY);
        $this->assertNotSame('s3cret!', $stored['password']);
        $this->assertSame('s3cret!', EmailSettings::current()->password);

        $transport = app(TenantMailer::class)->mailer()->getSymfonyTransport();
        $this->assertSame('smtps://smtp.acme.example', (string) $transport, 'SSL on 465 (the default port for smtps)');
    }

    public function test_emailing_a_document_attaches_the_pdf_and_logs_it(): void
    {
        config(['zanix.platform_email' => true]);
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();
        Mail::fake();

        (new SendDocumentEmail('company', $this->company->id, ['jaff@example.com'], ['boss@example.com'], 'Our company', 'Hello', null, 'ar', $this->admin->id))
            ->handle(app(TenantMailer::class), app(PrintRenderer::class), app(AuditTrail::class));

        Mail::assertSent(DocumentMail::class, function (DocumentMail $mail) {
            return $mail->hasTo('jaff@example.com') && $mail->subjectLine === 'Our company'
                && str_starts_with($mail->pdf, '%PDF') && $mail->direction === 'rtl';
        });
        $this->assertSame(['to' => 'jaff@example.com, boss@example.com'], app(AuditTrail::class)->for($this->companyDoc)->first()->details);
        $this->assertSame(1, $this->admin->notifications()->count(), 'The sender is told it has gone');
    }

    public function test_a_failed_email_tells_the_sender_why(): void
    {
        (new SendDocumentEmail('company', $this->company->id, ['x@example.com'], [], 'S', 'M', null, 'en', $this->admin->id))
            ->failed(new \RuntimeException('535 Authentication failed'));

        $this->assertStringContainsString('535 Authentication failed', json_encode($this->admin->notifications()->first()->data));
    }

    public function test_the_email_button_queues_the_email_or_explains_the_missing_setup(): void
    {
        Queue::fake();

        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            ->callAction('email', ['to' => ['jaff@example.com'], 'subject' => 'S', 'message' => 'M'])
            ->assertNotified('Email isn\'t set up for this company, so nothing was sent. An administrator can set it up under Settings → Email.');
        Queue::assertNothingPushed();

        config(['zanix.platform_email' => true]);
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();
        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            ->callAction('email', ['to' => ['jaff@example.com'], 'subject' => 'S', 'message' => 'M'])
            ->assertHasNoActionErrors();
        Queue::assertPushed(SendDocumentEmail::class, fn ($job) => $job->to === ['jaff@example.com'] && $job->userId === $this->admin->id);
    }

    public function test_zanix_email_is_not_offered_while_it_is_switched_off(): void
    {
        Livewire::test(EmailSettingsPage::class)->assertDontSee('From Zanix\'s email')->assertSee('From our own email account');
    }

    public function test_admins_save_email_settings(): void
    {
        Livewire::test(EmailSettingsPage::class)
            ->fillForm(['mode' => 'own', 'host' => 'smtp.acme.example', 'port' => 587, 'encryption' => 'tls', 'username' => 'u', 'password' => 'p', 'from_address' => 'info@acme.example'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(EmailSettings::current()->isConfigured());
        $this->assertSame('p', EmailSettings::current()->password);

        Livewire::test(EmailSettingsPage::class)->fillForm(['password' => ''])->call('save');
        $this->assertSame('p', EmailSettings::current()->password, 'An empty password box keeps the saved password');
    }

    public function test_whatsapp_sends_the_pdf_through_the_browser_and_logs_it(): void
    {
        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            // Arabic digits are already 0-9 here: the browser and the NormalizeDigits middleware convert them first (tested there).
            ->callAction('whatsapp', ['phone' => '+964 750 123 4567', 'message' => 'Our details', 'language' => 'ar'])
            ->assertHasNoActionErrors();

        $this->assertSame(['to' => '+9647501234567'], app(AuditTrail::class)->for($this->companyDoc)->first()->details, 'Spaces removed for wa.me');
    }

    public function test_users_link_telegram_with_a_one_time_code(): void
    {
        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);
        $bot = app(TelegramBot::class);
        $code = $bot->linkCode($this->admin);

        $reply = $bot->receive('555', "/start {$code}");

        $this->assertSame('Done. Acme Admin, you will get Zanix ERP alerts for Acme Trading here.', $reply);
        $this->assertSame('555', $this->admin->fresh()->telegram_chat_id);
        $this->assertFalse(DB::connection('central')->table('telegram_link_codes')->where('code', $code)->exists(), 'Codes work once');
        $this->assertStringStartsWith('Send the code shown in Zanix ERP', $bot->receive('555', $code));
    }

    public function test_expired_codes_are_refused(): void
    {
        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);
        $code = app(TelegramBot::class)->linkCode($this->admin);
        $this->travel(16)->minutes();

        $this->assertStringStartsWith('Send the code shown', app(TelegramBot::class)->receive('555', $code));
        $this->assertNull($this->admin->fresh()->telegram_chat_id);
    }

    public function test_the_webhook_only_accepts_telegram(): void
    {
        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        tenancy()->end();

        $this->postJson('http://zanix.test/telegram/webhook', ['message' => ['chat' => ['id' => 1], 'text' => 'hi']])->assertForbidden();
        $this->postJson('http://zanix.test/telegram/webhook', ['message' => ['chat' => ['id' => 1], 'text' => 'hi']], ['X-Telegram-Bot-Api-Secret-Token' => 'S'])->assertNoContent();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/botT/sendMessage') && $request['chat_id'] === '1');
    }

    public function test_linked_users_get_security_alerts_in_telegram(): void
    {
        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->admin->update(['telegram_chat_id' => '777']);
        $session = UserSession::query()->create(['token' => (string) Str::uuid(), 'user_id' => $this->admin->id, 'device_id' => str_repeat('x', 40), 'device_label' => 'Safari on iPhone', 'ip_address' => '10.0.0.9', 'status' => 'active', 'last_active_at' => now()]);

        $this->admin->notify(new NewDeviceSignIn($session));

        Http::assertSent(fn ($request) => $request['chat_id'] === '777' && str_contains($request['text'], 'Safari on iPhone'));
        $this->assertSame(1, $this->admin->notifications()->count(), 'Also in-app');
    }

    public function test_the_telegram_page_shows_the_code(): void
    {
        config(['services.telegram' => ['bot_token' => 'T', 'bot_username' => 'ZanixBot', 'webhook_secret' => 'S']]);

        Livewire::test(TelegramPage::class)
            ->callAction('connect')
            ->assertSee('@ZanixBot')
            ->assertSee('https://t.me/ZanixBot?start=', false);
    }
}

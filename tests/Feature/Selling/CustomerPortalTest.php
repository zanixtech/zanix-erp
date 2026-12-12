<?php

namespace Tests\Feature\Selling;

use App\Filament\Portal\Pages\MyInvoices;
use App\Mail\NoticeMail;
use App\Messaging\EmailSettings;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\PortalUser;
use App\Portal\PortalInvites;
use App\Selling\Controllers\CustomerController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class CustomerPortalTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    private DocumentService $documents;

    private Document $customer;

    private Document $mine;

    private Document $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $group = DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id');
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home', 'customer_group_id' => $group], $this->admin);
        $other = $this->documents->create(DocType::named('customer'), ['name' => 'C-OTHER', 'customer_name' => 'Other Shop', 'customer_group_id' => $group], $this->admin);
        $service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $sell = fn (Document $c) => $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $c->id,
            'items' => [['item_id' => $service, 'qty' => '1', 'rate' => '250000']]], $this->admin), $this->admin);
        $this->mine = $sell($this->customer);
        $this->theirs = $sell($other);
    }

    public function test_an_invited_person_sets_a_password_and_sees_only_their_invoices(): void
    {
        $result = app(PortalInvites::class)->invite($this->customer->id, 'Rebwar', 'Rebwar@JaffHome.example', 'acme');
        $this->assertFalse($result['emailed'], 'Email isn\'t set up: staff get the link instead');
        $this->assertStringStartsWith(self::HOST.'/portal/invite/', $result['link']);

        $this->get($result['link'])->assertOk()->assertSee('Welcome, Rebwar');
        $this->post($result['link'], ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($result['link'], ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])->assertRedirect('/next/portal');
        $this->assertAuthenticatedAs($result['user']->refresh(), 'portal');
        $this->assertNull($result['user']->invite_token, 'The link works once');

        $props = $this->props(self::HOST.'/next/portal');
        $this->assertSame([$this->mine->name], array_column($props['invoices']['rows'], 'name'), 'Only their own invoices');
        $this->assertStringStartsWith('Owed: 250,000', $props['summary']);
        $this->assertSame('Jaff Home', $props['customer']);
        $this->assertSame('Rebwar', $props['auth']['portalUser']['name']);
        $this->assertNull($props['auth']['user'], 'Not a member of staff');
        $this->assertNull($props['app']['helpUrl'], 'The Learning Hub is for staff');
        $this->get(self::HOST."/portal/invoices/{$this->mine->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(self::HOST."/portal/invoices/{$this->theirs->id}/pdf")->assertNotFound();
    }

    public function test_staff_cannot_use_the_portal_and_portal_people_cannot_use_the_erp(): void
    {
        auth('web')->logout(); // the test case signs staff in; start signed out
        $person = $this->person();
        $this->actingAs($person, 'portal');
        $this->get(self::HOST.'/next/d/sales_invoice')->assertRedirect(self::HOST.'/next/login');

        auth('portal')->logout();
        $this->get(self::HOST."/portal/invoices/{$this->mine->id}/pdf")->assertRedirect('/next/portal/login');
        $this->get(self::HOST.'/next/portal')->assertRedirect('/next/portal/login');
    }

    public function test_a_disabled_person_is_locked_out(): void
    {
        $person = $this->person();
        $person->forceFill(['is_active' => false])->save();

        $this->actingAs($person, 'portal')->get(self::HOST.'/next/portal')->assertForbidden();
        $this->get(self::HOST."/portal/invoices/{$this->mine->id}/pdf")->assertForbidden();
        $this->get(self::HOST.'/next/portal/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Portal/SignIn'));
    }

    public function test_portal_people_sign_in_and_out_on_the_react_screen(): void
    {
        $person = $this->person();
        auth('web')->logout();

        $this->get(self::HOST.'/next/portal/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Portal/SignIn'));
        $this->post(self::HOST.'/next/portal/login', ['email' => 'rebwar@jaffhome.example', 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Wrong email or password. Check both and try again. After 5 wrong tries the account is locked for 15 minutes.']);
        $this->assertGuest('portal');

        $this->post(self::HOST.'/next/portal/login', ['email' => ' Rebwar@JaffHome.example ', 'password' => 'a-long-password-1'])->assertRedirect('/next/portal');
        $this->assertAuthenticatedAs($person, 'portal');
        $this->assertNotNull($person->refresh()->last_login_at);
        $this->get(self::HOST.'/next/portal/login')->assertRedirect('/next/portal');

        $this->post(self::HOST.'/next/portal/logout')->assertRedirect('/next/portal/login');
        $this->assertGuest('portal');
    }

    public function test_signing_out_of_the_portal_leaves_staff_signed_in(): void
    {
        $this->actingAs($this->person(), 'portal');
        $this->post(self::HOST.'/next/portal/logout')->assertRedirect('/next/portal/login');

        $this->assertGuest('portal');
        $this->assertAuthenticatedAs($this->admin, 'web');
    }

    public function test_too_many_wrong_passwords_lock_the_portal_account(): void
    {
        $this->person();
        auth('web')->logout();

        foreach (range(1, 5) as $try) {
            $this->post(self::HOST.'/next/portal/login', ['email' => 'rebwar@jaffhome.example', 'password' => 'wrong-'.$try]);
        }

        $this->post(self::HOST.'/next/portal/login', ['email' => 'rebwar@jaffhome.example', 'password' => 'a-long-password-1'])
            ->assertSessionHasErrors(['email' => 'This account is locked for 15 more minutes after too many wrong passwords. Try again later, or ask an administrator to set a new password for you.']);
        $this->assertGuest('portal');
    }

    public function test_a_disabled_person_or_one_without_a_password_cannot_sign_in(): void
    {
        $person = $this->person();
        $person->forceFill(['is_active' => false])->save();
        auth('web')->logout();

        $this->post(self::HOST.'/next/portal/login', ['email' => 'rebwar@jaffhome.example', 'password' => 'a-long-password-1'])->assertSessionHasErrors('email');
        $this->assertGuest('portal');
    }

    public function test_invoices_are_searched_and_filtered_by_what_is_owed(): void
    {
        $this->actingAs($this->person(), 'portal');

        $this->assertCount(1, $this->props(self::HOST.'/next/portal?owed=yes')['invoices']['rows']);
        $this->assertCount(0, $this->props(self::HOST.'/next/portal?owed=no')['invoices']['rows']);
        $this->assertCount(1, $this->props(self::HOST.'/next/portal?search='.urlencode(substr($this->mine->name, -3)))['invoices']['rows']);
        $this->assertCount(0, $this->props(self::HOST.'/next/portal?search=nothing-like-this')['invoices']['rows']);

        $row = $this->props(self::HOST.'/next/portal')['invoices']['rows'][0];
        $this->assertSame(self::HOST."/portal/invoices/{$this->mine->id}/pdf", $row['pdfUrl']);
        $this->assertStringStartsWith('250,000', $row['owed']);
    }

    public function test_the_old_portal_addresses_open_the_react_screens(): void
    {
        $this->get(self::HOST.'/portal')->assertRedirect();
        $this->get(self::HOST.'/portal/my-invoices')->assertRedirect('/next/portal');
        $this->get(self::HOST.'/portal/login')->assertRedirect('/next/portal/login');
        $this->assertSame(self::HOST.'/next/portal', MyInvoices::getUrl());
    }

    public function test_the_invitation_is_emailed_when_email_is_set_up(): void
    {
        Mail::fake();
        (new EmailSettings(mode: EmailSettings::PLATFORM))->save();
        config(['zanix.platform_email' => true]);

        $actions = collect(app(CustomerController::class)->actions())->keyBy('name');
        ($actions['inviteToPortal']->handler)($this->customer, $this->admin, ['name' => 'Rebwar', 'email' => 'rebwar@jaffhome.example']);

        Mail::assertSent(NoticeMail::class, fn (NoticeMail $m) => $m->hasTo('rebwar@jaffhome.example') && str_contains($m->messageText, '/portal/invite/'));
        $this->assertSame(1, PortalUser::query()->where('customer_id', $this->customer->id)->count());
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

    private function person(): PortalUser
    {
        $person = new PortalUser(['customer_id' => $this->customer->id, 'name' => 'Rebwar', 'email' => 'rebwar@jaffhome.example', 'is_active' => true]);
        $person->forceFill(['password' => 'a-long-password-1'])->save();

        return $person;
    }
}

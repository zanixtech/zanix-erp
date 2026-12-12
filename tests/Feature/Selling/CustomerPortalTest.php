<?php

namespace Tests\Feature\Selling;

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
        $this->post($result['link'], ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])->assertRedirect('/portal');
        $this->assertAuthenticatedAs($result['user']->refresh(), 'portal');
        $this->assertNull($result['user']->invite_token, 'The link works once');

        $this->get(self::HOST.'/portal/my-invoices')->assertOk()->assertSee($this->mine->name)->assertDontSee($this->theirs->name)->assertSee('Owed: 250,000');
        $this->get(self::HOST."/portal/invoices/{$this->mine->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(self::HOST."/portal/invoices/{$this->theirs->id}/pdf")->assertNotFound();
    }

    public function test_staff_cannot_use_the_portal_and_portal_people_cannot_use_the_erp(): void
    {
        auth('web')->logout(); // the test case signs staff in; start signed out
        $person = $this->person();
        $this->actingAs($person, 'portal');
        $this->get(self::HOST.'/next/d/sales_invoice')->assertRedirect(self::HOST.'/login');

        auth('portal')->logout();
        $this->get(self::HOST."/portal/invoices/{$this->mine->id}/pdf")->assertRedirect('/portal/login');
    }

    public function test_a_disabled_person_is_locked_out(): void
    {
        $person = $this->person();
        $person->forceFill(['is_active' => false])->save();

        $this->actingAs($person, 'portal')->get(self::HOST.'/portal/my-invoices')->assertForbidden();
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

    private function person(): PortalUser
    {
        $person = new PortalUser(['customer_id' => $this->customer->id, 'name' => 'Rebwar', 'email' => 'rebwar@jaffhome.example', 'is_active' => true]);
        $person->forceFill(['password' => 'a-long-password-1'])->save();

        return $person;
    }
}

<?php

namespace Tests\Feature\Frontend;

use App\Filament\App\Pages\PortalUsersPage;
use App\Filament\App\Resources\NamingSeries\NamingSeriesResource;
use App\Filament\App\Resources\PrintFormats\PrintFormatResource;
use App\Filament\App\Resources\Webhooks\WebhookResource;
use App\Jobs\DeliverWebhook;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\PortalUser;
use App\Models\PrintFormat;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use App\Webhooks\UrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Naming series, print formats, webhooks and customer portal users on the React screens (spec §4.2, §4.6, §4.13, §6.3). */
class SettingsScreensTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        UrlGuard::$resolver = fn (string $host) => $host === 'hooks.example.com' ? ['93.184.216.34'] : [];
    }

    protected function tearDown(): void
    {
        UrlGuard::$resolver = null;
        parent::tearDown();
    }

    public function test_admins_set_up_numbering_with_an_example_as_they_type(): void
    {
        $customer = DocType::named('customer');
        $this->getJson(self::APP.'/next/settings/naming-series/example?'.http_build_query(['pattern' => 'CUST-.YYYY.-.####']))->assertExactJson(['example' => 'CUST-'.now()->year.'-0001', 'error' => null]);
        $this->assertStringContainsString('exactly one counter', $this->getJson(self::APP.'/next/settings/naming-series/example?pattern=CUST')->json('error'));

        $this->post(self::APP.'/next/settings/naming-series', ['doc_type_id' => $customer->id, 'pattern' => 'CUST'])->assertSessionHasErrors('pattern');
        $this->post(self::APP.'/next/settings/naming-series', ['doc_type_id' => $customer->id, 'company_id' => $this->company->id, 'pattern' => 'CUST-.####', 'is_default' => true])->assertSessionHasNoErrors();

        $series = NamingSeries::query()->where('pattern', 'CUST-.####')->sole();
        $this->assertSame([$this->company->id, true], [$series->company_id, $series->is_default]);
        $row = collect($this->props(self::APP.'/next/settings/naming-series')['series'])->firstWhere('id', $series->id);
        $this->assertSame(['CUST-0001', 'Acme Trading'], [$row['example'], $row['company']]);

        $this->put(self::APP."/next/settings/naming-series/{$series->id}", ['doc_type_id' => $customer->id, 'pattern' => 'C-.###'])->assertSessionHasNoErrors();
        $this->assertSame(['C-.###', null, false], [$series->refresh()->pattern, $series->company_id, $series->is_default]);
        $this->delete(self::APP."/next/settings/naming-series/{$series->id}")->assertRedirect();
        $this->assertNull(NamingSeries::query()->find($series->id));
    }

    public function test_admins_write_print_formats_with_template_checks_and_one_default(): void
    {
        $company = DocType::named('company');
        $this->assertStringContainsString('company.name', $this->props(self::APP.'/next/settings/print-formats/create')['starter']);
        $form = ['doc_type_id' => $company->id, 'paper' => 'A4', 'orientation' => 'P'];

        $this->post(self::APP.'/next/settings/print-formats', $form + ['name' => 'Bad', 'template' => '{% include "x" %}'])->assertSessionHasErrors('template');
        $this->post(self::APP.'/next/settings/print-formats', $form + ['name' => 'First', 'template' => '<p>{{ doc.name }}</p>', 'is_default' => true])->assertSessionHasNoErrors();
        $first = PrintFormat::query()->where('name', 'First')->sole();
        $this->post(self::APP.'/next/settings/print-formats', $form + ['name' => 'First', 'template' => '<p>x</p>'])
            ->assertSessionHasErrors(['name' => 'This document type already has a print format with this name. Choose another name.']);
        $this->post(self::APP.'/next/settings/print-formats', $form + ['name' => 'Second', 'template' => '<p>x</p>', 'is_default' => true])
            ->assertRedirect('/next/settings/print-formats/'.($first->id + 1).'/edit');

        $this->assertSame([false, true], [$first->refresh()->is_default, PrintFormat::query()->where('name', 'Second')->sole()->is_default], 'One default per document type');
        $preview = $this->props(self::APP."/next/settings/print-formats/{$first->id}/edit")['preview'];
        $this->assertStringContainsString("/print/company/{$this->company->id}", $preview['url']);
        $this->assertStringContainsString("format={$first->id}", $preview['url']);

        $this->delete(self::APP."/next/settings/print-formats/{$first->id}")->assertRedirect('/next/settings/print-formats');
        $this->assertSame(['Second'], array_column($this->props(self::APP.'/next/settings/print-formats')['formats'], 'name'));
    }

    public function test_admins_create_webhooks_test_them_and_retry_failed_deliveries(): void
    {
        $this->post(self::APP.'/next/settings/webhooks', ['name' => 'Bad', 'url' => 'http://127.0.0.1/x', 'events' => ['created']])->assertSessionHasErrors('url');
        $this->post(self::APP.'/next/settings/webhooks', ['name' => 'Shop', 'url' => 'https://hooks.example.com/zanix', 'events' => []])
            ->assertSessionHasErrors(['events' => 'Choose at least one event to send.']);
        $response = $this->post(self::APP.'/next/settings/webhooks', ['name' => 'Shop', 'url' => 'https://hooks.example.com/zanix', 'events' => ['created', 'submitted'], 'is_active' => true]);

        $webhook = Webhook::query()->sole();
        $response->assertRedirect("/next/settings/webhooks/{$webhook->id}/edit");
        $this->assertSame(48, strlen($webhook->secret), 'A secret is generated');
        $this->assertSame($webhook->secret, $this->props(self::APP."/next/settings/webhooks/{$webhook->id}/edit")['secret'], 'Shown to administrators to check signatures');

        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->post(self::APP."/next/settings/webhooks/{$webhook->id}/test")->assertRedirect();
        $this->assertSame('Test delivered (HTTP 200).', session(NoticeDisplay::SESSION_KEY)[0]['title']);

        Queue::fake();
        $failed = WebhookDelivery::query()->create(['webhook_id' => $webhook->id, 'event' => 'created', 'payload' => ['doctype' => 'customer', 'id' => 4], 'status' => 'failed', 'error' => 'Timed out']);
        $deliveries = $this->props(self::APP."/next/settings/webhooks/{$webhook->id}/edit")['deliveries'];
        $this->assertSame(['customer #4', 'failed'], [$deliveries[0]['document'], $deliveries[0]['status']]);
        $this->post(self::APP.$deliveries[0]['retryUrl'])->assertRedirect();
        $this->assertSame('pending', $failed->refresh()->status);
        Queue::assertPushed(DeliverWebhook::class);
        $this->post(self::APP.$deliveries[0]['retryUrl'])->assertStatus(409);

        $this->delete(self::APP."/next/settings/webhooks/{$webhook->id}")->assertRedirect('/next/settings/webhooks');
        $this->assertSame(0, Webhook::query()->count());
    }

    public function test_staff_who_change_customers_manage_portal_users(): void
    {
        $group = DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id');
        $customer = app(DocumentService::class)->create(DocType::named('customer'), ['name' => 'C-JAFF', 'customer_name' => 'Jaff Home', 'customer_group_id' => $group], $this->admin);
        $rebwar = PortalUser::query()->create(['customer_id' => $customer->id, 'name' => 'Rebwar', 'email' => 'rebwar@jaffhome.example', 'is_active' => true]);
        PortalUser::query()->create(['customer_id' => $customer->id, 'name' => 'Sara', 'email' => 'sara@jaffhome.example', 'is_active' => true]);

        $props = $this->props(self::APP.'/next/portal-users?search=REB');
        $this->assertSame([['Rebwar', 'Jaff Home', 'Invited']], array_map(fn ($r) => [$r['name'], $r['customer'], $r['password']], $props['users']['rows']));

        $this->post(self::APP."/next/portal-users/{$rebwar->id}/toggle")->assertRedirect();
        $this->assertFalse($rebwar->refresh()->is_active);
        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->post(self::APP."/next/portal-users/{$rebwar->id}/resend")->assertRedirect();
        $notice = session(NoticeDisplay::SESSION_KEY)[0];
        $this->assertSame('Your email isn\'t set up, so nothing was sent.', $notice['title']);
        $this->assertStringContainsString('/portal/invite/', $notice['body'], 'Staff get the link to pass on');
    }

    public function test_people_who_cannot_change_customers_cannot_manage_portal_users(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next/portal-users')->assertForbidden();
        $this->post(self::APP.'/next/portal-users/1/toggle')->assertForbidden();
    }

    public function test_the_old_addresses_lead_to_the_react_screens(): void
    {
        $this->get(self::APP.'/settings/naming-series')->assertRedirect('/next/settings/naming-series');
        $this->get(self::APP.'/settings/print-formats/create')->assertRedirect('/next/settings/print-formats/create');
        $this->get(self::APP.'/portal-users')->assertRedirect('/next/portal-users');

        $this->assertSame(self::APP.'/next/settings/naming-series', NamingSeriesResource::getUrl());
        $this->assertSame(self::APP.'/next/settings/print-formats/create', PrintFormatResource::getUrl('create'));
        $this->assertSame(self::APP.'/next/settings/webhooks/7/edit', WebhookResource::getUrl('edit', ['record' => 7]));
        $this->assertSame(self::APP.'/next/portal-users', PortalUsersPage::getUrl());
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

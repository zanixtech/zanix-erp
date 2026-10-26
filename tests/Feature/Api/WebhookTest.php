<?php

namespace Tests\Feature\Api;

use App\Filament\App\Resources\Webhooks\Pages\CreateWebhook;
use App\Jobs\DeliverWebhook;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Webhooks\UrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class WebhookTest extends MetadataTestCase
{
    private DocType $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $this->orders->id, 'pattern' => 'ORD-.####']);
        UrlGuard::$resolver = fn (string $host) => match ($host) {
            'hooks.example.com' => ['93.184.216.34'],
            'sneaky.example.com' => ['10.0.0.5'],
            default => [],
        };
    }

    protected function tearDown(): void
    {
        UrlGuard::$resolver = null;
        parent::tearDown();
    }

    private function webhook(array $overrides = []): Webhook
    {
        return Webhook::query()->create($overrides + [
            'name' => 'Shop', 'url' => 'https://hooks.example.com/zanix', 'events' => Webhook::EVENTS, 'secret' => 'shh', 'is_active' => true,
        ]);
    }

    public function test_document_changes_are_delivered_signed(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $this->webhook();

        $order = app(DocumentService::class)->create($this->orders, ['customer_name' => 'Jaff Home', 'amount' => '100'], $this->admin);

        Http::assertSent(function (Request $request) use ($order) {
            $body = $request->body();

            return $request->url() === 'https://hooks.example.com/zanix'
                && $request->header('X-Zanix-Event')[0] === 'created'
                && $request->header('X-Zanix-Signature')[0] === 'sha256='.hash_hmac('sha256', $body, 'shh')
                && $request['doctype'] === 'test_order' && $request['id'] === $order->id
                && $request['data']['customer_name'] === 'Jaff Home' && $request['data']['amount'] === '100.000';
        });
        $this->assertSame('succeeded', WebhookDelivery::query()->sole()->status);
    }

    public function test_updates_carry_what_changed_and_only_chosen_events_are_sent(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $this->webhook(['events' => ['updated']]);
        $service = app(DocumentService::class);

        $order = $service->create($this->orders, ['customer_name' => 'A', 'amount' => '1'], $this->admin);
        $service->update($order, ['status' => 'Paid'], $this->admin);
        $service->submit($order->fresh(), $this->admin);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['event'] === 'updated' && $r['changes']['fields'][0]['field'] === 'status' && $r['changes']['fields'][0]['new'] === 'Paid');
    }

    public function test_a_webhook_for_one_doc_type_ignores_others(): void
    {
        Http::fake();
        $this->webhook(['doc_type_id' => DocType::named('company')->id]);

        app(DocumentService::class)->create($this->orders, ['customer_name' => 'A', 'amount' => '1'], $this->admin);

        Http::assertNothingSent();
    }

    public function test_failures_are_retried_and_recorded(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('down', 503)]);
        Queue::fake();
        $this->webhook();
        app(DocumentService::class)->create($this->orders, ['customer_name' => 'A', 'amount' => '1'], $this->admin);
        $delivery = WebhookDelivery::query()->sole();

        try {
            (new DeliverWebhook($delivery->id))->handle(app(UrlGuard::class));
            $this->fail('A 503 must throw so the queue retries.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The receiver answered HTTP 503.', $e->getMessage());
        }
        $this->assertSame([60, 300, 1800, 7200], (new DeliverWebhook(1))->backoff());

        (new DeliverWebhook($delivery->id))->failed(new \RuntimeException('The receiver answered HTTP 503.'));
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame(503, $delivery->fresh()->response_code);
    }

    public function test_private_and_local_addresses_are_refused(): void
    {
        $guard = app(UrlGuard::class);

        $this->assertNull($guard->problem('https://hooks.example.com/zanix'));
        $this->assertStringContainsString('private or reserved', $guard->problem('https://sneaky.example.com/x'));
        $this->assertStringContainsString('private or reserved', $guard->problem('http://127.0.0.1:8000/x'));
        $this->assertStringContainsString('private or reserved', $guard->problem('http://169.254.169.254/latest/meta-data'));
        $this->assertStringContainsString('not "localhost"', $guard->problem('http://localhost/x'));
        $this->assertStringContainsString('starting with https://', $guard->problem('ftp://hooks.example.com'));
    }

    public function test_an_address_that_became_private_is_not_called(): void
    {
        Http::fake();
        $webhook = $this->webhook(['url' => 'https://sneaky.example.com/x']); // e.g. DNS changed after saving
        $delivery = WebhookDelivery::query()->create(['webhook_id' => $webhook->id, 'event' => 'ping', 'payload' => ['event' => 'ping']]);

        (new DeliverWebhook($delivery->id))->handle(app(UrlGuard::class));

        Http::assertNothingSent();
        $this->assertSame('failed', $delivery->fresh()->status);
    }

    public function test_admins_create_webhooks_with_the_address_checked(): void
    {
        Livewire::test(CreateWebhook::class)
            ->fillForm(['name' => 'Bad', 'url' => 'http://127.0.0.1/x', 'events' => ['created']])
            ->call('create')
            ->assertHasFormErrors(['url']);

        Livewire::test(CreateWebhook::class)
            ->fillForm(['name' => 'Shop', 'url' => 'https://hooks.example.com/zanix', 'events' => ['created', 'submitted']])
            ->call('create')
            ->assertHasNoFormErrors();

        $webhook = Webhook::query()->sole();
        $this->assertSame(48, strlen($webhook->secret), 'A secret is generated');
        $this->assertNotSame($webhook->secret, \DB::table('webhooks')->value('secret'), 'Stored encrypted');
    }
}

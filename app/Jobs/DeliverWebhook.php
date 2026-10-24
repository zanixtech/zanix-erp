<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Webhooks\UrlGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sends one webhook delivery, signed so the receiver can check it came from
 * Zanix: X-Zanix-Signature = "sha256=" + HMAC-SHA256(body, webhook secret).
 * Retried with growing waits if the receiver is down.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public int $deliveryId) {}

    /** @return list<int> seconds between attempts */
    public function backoff(): array
    {
        return [60, 300, 1800, 7200];
    }

    public function handle(UrlGuard $guard): void
    {
        $delivery = WebhookDelivery::query()->with('webhook')->find($this->deliveryId);
        if (! $delivery || ! $delivery->webhook) {
            return;
        }

        $webhook = $delivery->webhook;
        $delivery->increment('attempts');

        if ($problem = $guard->problem($webhook->url)) {
            $delivery->update(['status' => 'failed', 'error' => $problem]);

            return; // never retry an address that isn't allowed
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = Http::timeout(10)->withoutRedirecting()->withHeaders([
            'Content-Type' => 'application/json',
            'User-Agent' => 'ZanixERP-Webhooks/1',
            'X-Zanix-Event' => $delivery->event,
            'X-Zanix-Delivery' => (string) $delivery->id,
            'X-Zanix-Signature' => 'sha256='.hash_hmac('sha256', $body, $webhook->secret),
        ])->withBody($body, 'application/json')->post($webhook->url);

        $delivery->update([
            'response_code' => $response->status(),
            'response_body' => Str::limit($response->body(), 2000),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException("The receiver answered HTTP {$response->status()}.");
        }

        $delivery->update(['status' => 'succeeded', 'delivered_at' => now(), 'error' => null]);
    }

    public function failed(Throwable $e): void
    {
        WebhookDelivery::query()->whereKey($this->deliveryId)->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 1000)]);
    }
}

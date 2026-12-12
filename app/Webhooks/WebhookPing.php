<?php

namespace App\Webhooks;

use App\Jobs\DeliverWebhook;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notices\Notice;
use Throwable;

/** "Send a test" on a webhook (spec §4.13): delivers a ping now and says how it went. */
final class WebhookPing
{
    public function send(Webhook $webhook): Notice
    {
        $delivery = WebhookDelivery::query()->create(['webhook_id' => $webhook->id, 'event' => 'ping', 'payload' => [
            'event' => 'ping', 'message' => 'Test from Zanix ERP', 'occurred_at' => now()->toIso8601String(), 'company_system' => tenant('id'),
        ]]);

        try {
            (new DeliverWebhook($delivery->id))->handle(app(UrlGuard::class));
        } catch (Throwable) {
            // The delivery records what went wrong.
        }

        $delivery->refresh();

        return $delivery->status === 'succeeded'
            ? Notice::success(__('Test delivered (HTTP :code).', ['code' => $delivery->response_code]))
            : Notice::danger(__('The test was not delivered.'))->persistent()
                ->body($delivery->error ?? __('The receiver answered HTTP :code.', ['code' => $delivery->response_code]));
    }
}

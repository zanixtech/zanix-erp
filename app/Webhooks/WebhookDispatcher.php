<?php

namespace App\Webhooks;

use App\Api\DocumentSerializer;
use App\Audit\Activity;
use App\Jobs\DeliverWebhook;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\Webhook;
use App\Models\WebhookDelivery;

/**
 * Turns document activity into webhook deliveries (spec §4.13). The payload
 * is taken now, so it shows the document as it was at that moment; sending
 * happens in the background with retries.
 */
class WebhookDispatcher
{
    private const EVENT_FOR = [
        'created' => 'created', 'amended' => 'created', 'updated' => 'updated',
        'submitted' => 'submitted', 'cancelled' => 'cancelled', 'deleted' => 'deleted',
    ];

    public function __construct(private readonly DocumentSerializer $serializer) {}

    public function dispatch(Document $document, DocumentActivity $activity): void
    {
        $event = self::EVENT_FOR[$activity->action] ?? null;
        if (! $event) {
            return;
        }

        $docType = $document->docType();
        $webhooks = Webhook::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('doc_type_id')->orWhere('doc_type_id', $docType->id))
            ->get()
            ->filter(fn (Webhook $w) => in_array($event, $w->events ?? [], true));

        if ($webhooks->isEmpty()) {
            return;
        }

        $payload = [
            'event' => $event,
            'doctype' => $docType->name,
            'id' => $document->getKey(),
            'data' => $event === 'deleted' ? null : $this->serializer->document($document->fresh() ?? $document),
            'changes' => $event === 'updated' ? $activity->details : null,
            'user' => $activity->user_id,
            'occurred_at' => $activity->created_at->toIso8601String(),
            'company_system' => tenant('id'),
        ];

        foreach ($webhooks as $webhook) {
            $delivery = WebhookDelivery::query()->create(['webhook_id' => $webhook->id, 'event' => $event, 'payload' => $payload]);
            DeliverWebhook::dispatch($delivery->id)->afterCommit();
        }
    }
}

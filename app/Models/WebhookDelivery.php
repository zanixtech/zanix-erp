<?php

namespace App\Models;

use App\Jobs\DeliverWebhook;
use App\Notices\Notice;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One attempt (with retries) to deliver an event to a webhook. */
#[Fillable(['webhook_id', 'event', 'payload', 'status', 'attempts', 'response_code', 'response_body', 'error', 'delivered_at'])]
class WebhookDelivery extends Model
{
    protected $casts = ['payload' => 'array', 'delivered_at' => 'datetime', 'attempts' => 'integer', 'response_code' => 'integer'];

    /** Tries a failed delivery again, on the queue. */
    public function retry(): Notice
    {
        $this->update(['status' => 'pending', 'error' => null]);
        DeliverWebhook::dispatch($this->id);

        return Notice::success(__('Delivery queued again.'));
    }

    /** @return BelongsTo<Webhook, $this> */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }
}

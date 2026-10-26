<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One attempt (with retries) to deliver an event to a webhook. */
#[Fillable(['webhook_id', 'event', 'payload', 'status', 'attempts', 'response_code', 'response_body', 'error', 'delivered_at'])]
class WebhookDelivery extends Model
{
    protected $casts = ['payload' => 'array', 'delivered_at' => 'datetime', 'attempts' => 'integer', 'response_code' => 'integer'];

    /** @return BelongsTo<Webhook, $this> */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }
}

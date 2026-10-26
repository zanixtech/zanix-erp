<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Where to tell another system that documents changed (spec §4.13). */
#[Fillable(['name', 'url', 'doc_type_id', 'events', 'secret', 'is_active'])]
#[Hidden(['secret'])]
class Webhook extends Model
{
    public const EVENTS = ['created', 'updated', 'submitted', 'cancelled', 'deleted'];

    protected $casts = ['events' => 'array', 'secret' => 'encrypted', 'is_active' => 'boolean'];

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}

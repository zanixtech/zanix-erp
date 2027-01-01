<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A note on a customer, with its files (the Notes tab; App\Selling\CustomerNotes). */
#[Fillable(['customer_id', 'body', 'is_pinned', 'created_by', 'edited_at'])]
class CustomerNote extends Model
{
    protected $casts = ['is_pinned' => 'boolean', 'edited_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Attachment, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(Attachment::class)->orderBy('id');
    }
}

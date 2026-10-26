<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry of a document's activity log (spec §4.5). */
#[Fillable(['doc_type_id', 'document_id', 'action', 'user_id', 'details'])]
class DocumentActivity extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

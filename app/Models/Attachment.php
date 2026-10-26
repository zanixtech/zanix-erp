<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file attached to a record (spec §4.13). */
#[Fillable(['doc_type_id', 'document_id', 'path', 'file_name', 'mime_type', 'size', 'role', 'uploaded_by'])]
class Attachment extends Model
{
    public const LOGO = 'logo';

    /** The item's picture (spec §6.2), printed on selling documents that ask for it. */
    public const ITEM_IMAGE = 'item_image';

    protected $casts = ['size' => 'integer'];

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }
}

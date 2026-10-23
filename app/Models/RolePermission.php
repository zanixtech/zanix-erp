<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['role_id', 'doc_type_id', 'can_read', 'can_create', 'can_write', 'can_delete', 'can_submit', 'can_cancel', 'can_backdate'])]
class RolePermission extends Model
{
    protected $casts = [
        'can_read' => 'boolean', 'can_create' => 'boolean', 'can_write' => 'boolean', 'can_delete' => 'boolean',
        'can_submit' => 'boolean', 'can_cancel' => 'boolean', 'can_backdate' => 'boolean',
    ];

    /** @return BelongsTo<DocType, $this> */
    public function docType(): BelongsTo
    {
        return $this->belongsTo(DocType::class);
    }
}

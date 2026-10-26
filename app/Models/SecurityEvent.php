<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry of the security log (spec §4.9). Never updated or deleted by the app. */
#[Fillable(['event', 'user_id', 'subject_user_id', 'ip_address', 'user_agent', 'details'])]
class SecurityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function subjectUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }
}

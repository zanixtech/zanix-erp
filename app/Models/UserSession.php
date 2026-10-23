<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One signed-in browser of a user (spec §4.9: sessions, device limit, idle logout). */
#[Fillable(['token', 'user_id', 'device_id', 'device_label', 'ip_address', 'user_agent', 'status', 'last_active_at', 'revoked_at', 'revoked_reason'])]
class UserSession extends Model
{
    public const ACTIVE = 'active';

    public const PENDING = 'pending';

    protected $casts = ['last_active_at' => 'datetime', 'revoked_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Not signed out, and used within the session lifetime. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('last_active_at', '>=', now()->subMinutes((int) config('session.lifetime')));
    }
}

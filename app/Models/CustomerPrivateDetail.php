<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's sign-in, API key or other secret (App\Selling\CustomerPrivateDetails).
 * Not a doc type on purpose: lists, search, the API, webhooks, reports, the
 * activity log and the data export never see it.
 */
#[Fillable(['customer_id', 'kind', 'title', 'url', 'username', 'secret', 'details', 'created_by', 'updated_by'])]
#[Hidden(['username', 'secret', 'details'])]
class CustomerPrivateDetail extends Model
{
    public const KINDS = ['email', 'website', 'api', 'server', 'other'];

    protected $casts = ['username' => 'encrypted', 'secret' => 'encrypted', 'details' => 'encrypted'];

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<Attachment, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(Attachment::class, 'private_detail_id')->orderBy('id');
    }
}

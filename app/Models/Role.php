<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A set of permissions given to users, e.g. "Cashier" (spec §4.11). */
#[Fillable(['name', 'description', 'max_discount', 'can_approve', 'can_see_private'])]
class Role extends Model
{
    protected $casts = ['can_approve' => 'boolean', 'can_see_private' => 'boolean'];

    /** @return HasMany<RolePermission, $this> */
    public function permissions(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }
}

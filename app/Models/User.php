<?php

namespace App\Models;

use App\Auth\HasTwoFactor;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/** A user of one tenant. Stored in the tenant's own database. */
#[Fillable(['name', 'email', 'password', 'locale', 'default_company_id', 'is_admin', 'is_active', 'telegram_chat_id'])]
#[Hidden(['password', 'remember_token', 'approval_pin', 'telegram_chat_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasTwoFactor, Notifiable;

    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'dashboard' => 'array',
            'sidebar' => 'array',
            'desktop' => 'array',
            'list_columns' => 'array',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function defaultCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'default_company_id');
    }

    /** The company new documents belong to unless the user picks another. */
    public function currentCompany(): ?Company
    {
        return $this->defaultCompany ?? Company::query()->orderBy('id')->first();
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    /**
     * Role ids, for permissions (spec §4.11) and per-role field defaults (spec §4.2).
     *
     * @return list<int>
     */
    public function roleIds(): array
    {
        return $this->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all();
    }
}

<?php

namespace App\Models;

use App\Auth\HasTwoFactor;
use App\Enums\OwnerRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** Zanix staff member signing in to the owner portal. */
#[Fillable(['name', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class OwnerUser extends Authenticatable
{
    use CentralConnection, HasFactory, HasTwoFactor, Notifiable;

    protected function casts(): array
    {
        return [
            'role' => OwnerRole::class,
            'is_active' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}

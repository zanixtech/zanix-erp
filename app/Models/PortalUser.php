<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Someone from a customer who signs in to the customer portal (spec §6.3):
 * they see that customer's invoices and nothing else.
 *
 * @property int $id
 * @property int $customer_id
 * @property string $name
 * @property string $email
 * @property ?string $password
 * @property ?string $locale
 * @property bool $is_active
 */
#[Fillable(['customer_id', 'name', 'email', 'locale', 'is_active'])]
#[Hidden(['password', 'remember_token', 'invite_token'])]
class PortalUser extends Authenticatable implements FilamentUser, HasName
{
    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'invite_expires_at' => 'datetime', 'last_login_at' => 'datetime'];
    }

    public function customerName(): ?string
    {
        return DB::table('customers')->where('id', $this->customer_id)->value('customer_name');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'portal' && $this->is_active && $this->password !== null;
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    /** A new one-time link to set the password; the plain token is returned once, only its hash is kept. */
    public function newInvite(): string
    {
        $token = Str::random(48);
        $this->forceFill(['invite_token' => hash('sha256', $token), 'invite_expires_at' => now()->addDays(7)])->save();

        return $token;
    }
}

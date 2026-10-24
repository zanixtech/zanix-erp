<?php

namespace App\Models;

use App\Enums\TenantStatus;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * A Zanix customer. Lives in the landlord database; owns one PostgreSQL
 * database and one subdomain (spec §4.1).
 *
 * @property string $id
 * @property string $name
 * @property TenantStatus $status
 * @property string $app_version
 * @property Carbon|null $trial_ends_at
 */
class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $casts = [
        'status' => TenantStatus::class,
        'trial_ends_at' => 'datetime',
    ];

    /** Columns stored as real columns instead of inside the "data" JSON. */
    public static function getCustomColumns(): array
    {
        return ['id', 'name', 'status', 'app_version', 'trial_ends_at', 'storage_limit_mb', 'created_at', 'updated_at'];
    }

    public function subdomain(): ?string
    {
        return $this->domains->first()?->domain;
    }

    public function url(string $path = '/'): string
    {
        return config('zanix.scheme').'://'.$this->subdomain().'.'.config('zanix.domain').'/'.ltrim($path, '/');
    }
}

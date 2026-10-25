<?php

namespace App\Models;

use App\Enums\TenantStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property ?int $plan_id
 * @property string $billing_cycle
 * @property ?int $pending_plan_id
 */
class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $casts = [
        'status' => TenantStatus::class,
        'trial_ends_at' => 'datetime',
        'paid_until' => 'date',
        'cancelled_at' => 'datetime',
        'delete_after' => 'date',
    ];

    /** Columns stored as real columns instead of inside the "data" JSON. */
    public static function getCustomColumns(): array
    {
        return ['id', 'name', 'status', 'app_version', 'trial_ends_at', 'storage_limit_mb', 'plan_id', 'billing_cycle', 'pending_plan_id', 'paid_until', 'status_reason', 'cancelled_at', 'delete_after', 'created_at', 'updated_at'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function pendingPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'pending_plan_id');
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

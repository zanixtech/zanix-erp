<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * A full backup of a customer's database (spec §8.2–8.3), kept 90 days.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $tenant_name
 * @property string $path
 * @property int $size
 */
class TenantBackup extends Model
{
    use CentralConnection;

    protected $casts = ['delete_after' => 'date'];
}

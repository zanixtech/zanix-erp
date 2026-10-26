<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * A payment from a customer to Zanix (spec §8.4).
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $amount
 * @property int $months
 */
#[Fillable(['tenant_id', 'tenant_name', 'amount', 'gateway', 'reference', 'months', 'covers_from', 'covers_until', 'received_on', 'note', 'recorded_by'])]
class SubscriptionPayment extends Model
{
    use CentralConnection;

    protected function casts(): array
    {
        return ['covers_from' => 'date', 'covers_until' => 'date', 'received_on' => 'date', 'voided_at' => 'datetime', 'amount' => 'decimal:2'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * A Zanix plan (spec §8.1), in the landlord database: its prices in USD and its
 * limits. Null limits mean unlimited.
 *
 * @property int $id
 * @property string $name
 * @property string $monthly_price
 * @property string $yearly_price
 * @property ?int $max_users
 * @property ?int $max_companies
 * @property int $storage_mb
 * @property list<string> $modules
 */
#[Fillable(['name', 'description', 'monthly_price', 'yearly_price', 'max_users', 'max_companies', 'storage_mb', 'modules', 'is_public', 'is_active', 'sort'])]
class Plan extends Model
{
    use CentralConnection;

    /** Modules a plan may include or leave out; Setup and Accounting are always included. */
    public const OPTIONAL_MODULES = ['stock' => 'Stock', 'selling' => 'Selling', 'buying' => 'Buying', 'pos' => 'POS', 'crm' => 'CRM'];

    protected function casts(): array
    {
        return ['modules' => 'array', 'is_public' => 'boolean', 'is_active' => 'boolean', 'monthly_price' => 'decimal:2', 'yearly_price' => 'decimal:2'];
    }

    public function includes(string $module): bool
    {
        return ! array_key_exists($module, self::OPTIONAL_MODULES) || in_array($module, $this->modules ?? [], true);
    }
}

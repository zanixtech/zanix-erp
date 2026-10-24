<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'cost_center_name', 'parent_cost_center_id', 'is_group', 'is_enabled'])]
class CostCenter extends Model
{
    protected $casts = ['is_group' => 'boolean', 'is_enabled' => 'boolean'];
}

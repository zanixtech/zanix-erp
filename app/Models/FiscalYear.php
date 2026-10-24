<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'year_name', 'year_start_date', 'year_end_date', 'is_closed', 'closing_reminded_at'])]
class FiscalYear extends Model
{
    protected $casts = ['year_start_date' => 'date', 'year_end_date' => 'date', 'is_closed' => 'boolean', 'closing_reminded_at' => 'datetime'];
}

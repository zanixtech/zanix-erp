<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'currency_name', 'symbol', 'fraction_digits', 'is_enabled'])]
class Currency extends Model
{
    protected $casts = ['fraction_digits' => 'integer', 'is_enabled' => 'boolean'];
}

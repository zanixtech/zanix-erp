<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A company inside a tenant; one tenant can hold several (spec §4.1). */
#[Fillable(['name', 'abbreviation', 'default_currency', 'tax_id'])]
class Company extends Model {}

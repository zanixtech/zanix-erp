<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A branch of a company (spec §4.1); users can be restricted to branches (spec §4.11). */
#[Fillable(['branch_name', 'company_id'])]
class Branch extends Model {}

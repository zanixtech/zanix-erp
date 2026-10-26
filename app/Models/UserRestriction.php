<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** The user may only see records linked to this value, e.g. branch Erbil (spec §4.11). */
#[Fillable(['user_id', 'doc_type_id', 'value_id'])]
class UserRestriction extends Model {}

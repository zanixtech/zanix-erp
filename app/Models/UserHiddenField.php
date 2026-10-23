<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** An optional field one user chose to hide on a form, for themselves only (spec §4.2). */
#[Fillable(['user_id', 'doc_type_id', 'fieldname'])]
class UserHiddenField extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;
}

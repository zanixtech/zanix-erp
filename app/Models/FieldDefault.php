<?php

namespace App\Models;

use App\Metadata\DefaultScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A default value for one field, set for a user, a role or a company (spec §4.2). */
#[Fillable(['doc_type_id', 'fieldname', 'scope', 'scope_id', 'value'])]
class FieldDefault extends Model
{
    protected $casts = ['scope' => DefaultScope::class];
}

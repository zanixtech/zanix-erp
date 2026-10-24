<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** One language's rules for saying amounts in words (spec §4.6). */
#[Fillable(['locale', 'rules', 'updated_by'])]
class NumberWordRules extends Model
{
    use CentralConnection;

    protected $primaryKey = 'locale';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $casts = ['rules' => 'array'];
}

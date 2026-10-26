<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'partner_name', 'share_percent', 'capital_account_id', 'withdrawal_account_id', 'is_enabled'])]
class Partner extends Model
{
    protected $casts = ['is_enabled' => 'boolean'];
}

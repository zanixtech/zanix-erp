<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A browser a user has signed in from before; a new one triggers an alert (spec §4.9). */
#[Fillable(['user_id', 'device_id', 'device_label', 'first_seen_at', 'last_seen_at'])]
class UserDevice extends Model
{
    public $timestamps = false;

    protected $casts = ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
}

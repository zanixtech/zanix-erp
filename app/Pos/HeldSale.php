<?php

namespace App\Pos;

use Illuminate\Database\Eloquent\Model;

/**
 * An offline till sale that couldn't be recorded when it arrived (spec §6.4:
 * never lost), kept with what was sold and why.
 *
 * @property int $id
 * @property int $pos_shift_id
 * @property string $payload
 * @property string $error
 */
class HeldSale extends Model
{
    protected $table = 'pos_offline_holds';

    protected $casts = ['sold_at' => 'datetime', 'resolved_at' => 'datetime'];
}

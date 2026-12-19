<?php

use App\ErpNext\RowLinks;
use Illuminate\Database\Migrations\Migration;

/**
 * Stock movements brought over from ERPNext before this release take the
 * expense account and cost centre a Zanix document would have given them, so
 * an earlier-dated entry that changes their value posts its correction to the
 * books. Only fills what is empty; nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowLinks::fill();
    }

    public function down(): void {}
};

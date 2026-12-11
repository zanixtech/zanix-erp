<?php

use App\ErpNext\RowLinks;
use Illuminate\Database\Migrations\Migration;

/**
 * Invoices brought over from ERPNext before this release: their stock
 * movements take their rows, and sold rows their cost-of-goods account, so a
 * return against them puts the goods and their cost back. Only fills what is
 * empty; nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowLinks::fill();
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Item images (spec §6.2): selling documents choose whether their print shows each item's image. */
return new class extends Migration
{
    private const TABLES = ['quotations', 'sales_orders', 'delivery_notes', 'sales_invoices'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->boolean('print_item_images')->default(false));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('print_item_images'));
        }
    }
};

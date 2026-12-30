<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A line's discount as an amount off the price of one unit, beside its percentage (Aga, 2026-12-31). */
return new class extends Migration
{
    private const LINES = ['quotation_items', 'sales_order_items', 'delivery_note_items', 'sales_invoice_items', 'purchase_order_items', 'purchase_receipt_items', 'purchase_invoice_items'];

    public function up(): void
    {
        foreach (self::LINES as $lines) {
            Schema::table($lines, fn (Blueprint $table) => $table->decimal('discount_amount', 21, 3)->nullable());
        }
    }

    public function down(): void
    {
        foreach (self::LINES as $lines) {
            Schema::table($lines, fn (Blueprint $table) => $table->dropColumn('discount_amount'));
        }
    }
};

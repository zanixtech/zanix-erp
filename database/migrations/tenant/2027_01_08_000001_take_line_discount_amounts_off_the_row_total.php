<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A line's discount amount is now off the row's total, not off each unit (Aga, 2027-01-02). Amounts
 * already saved were per unit: times the quantity they are the same discount, and no total changes.
 */
return new class extends Migration
{
    private const LINES = ['quotation_items', 'sales_order_items', 'delivery_note_items', 'sales_invoice_items', 'purchase_order_items', 'purchase_receipt_items', 'purchase_invoice_items'];

    public function up(): void
    {
        foreach (self::LINES as $lines) {
            DB::table($lines)->whereNotNull('discount_amount')->whereNotNull('qty')->update(['discount_amount' => DB::raw('round(discount_amount * qty, 3)')]);
        }
    }

    public function down(): void
    {
        foreach (self::LINES as $lines) {
            DB::table($lines)->whereNotNull('discount_amount')->where('qty', '>', 0)->update(['discount_amount' => DB::raw('round(discount_amount / qty, 3)')]);
        }
    }
};

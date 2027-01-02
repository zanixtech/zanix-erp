<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sales return's own design (Aga, 2027-01-02): money given back before the debt is lowered, free goods the
 * customer keeps and pays for, damaged goods kept apart, and why the goods came back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->boolean('cash_first')->default(false);
            $table->decimal('refunded_amount', 21, 3)->default(0);
            $table->string('goods_condition', 30)->default('Good');
            $table->string('return_reason', 40)->nullable()->index();
            $table->string('approved_for', 64)->nullable();
        });
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->decimal('damaged_qty', 21, 6)->nullable();
            $table->boolean('is_kept')->default(false);
        });
        Schema::table('warehouses', fn (Blueprint $table) => $table->boolean('is_damaged')->default(false)->index());

        // Until now a refund paid back whatever didn't lower the invoice.
        DB::table('sales_returns')->where('refund_mode', 'Refund')->where('docstatus', '>', 0)->whereRaw('grand_total > applied_to_invoice')
            ->update(['refunded_amount' => DB::raw('grand_total - applied_to_invoice')]);
    }

    public function down(): void
    {
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn('is_damaged'));
        Schema::table('sales_return_items', fn (Blueprint $table) => $table->dropColumn(['damaged_qty', 'is_kept']));
        Schema::table('sales_returns', fn (Blueprint $table) => $table->dropColumn(['cash_first', 'refunded_amount', 'goods_condition', 'return_reason', 'approved_for']));
    }
};

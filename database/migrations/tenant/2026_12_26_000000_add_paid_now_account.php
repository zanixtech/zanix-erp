<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cash or bank account an invoice's "paid now" goes into, shown on the form
 * (NLD's "Cash / Bank Account"): always the account of the payment method chosen.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_invoices', 'purchase_invoices'] as $invoices) {
            Schema::table($invoices, function (Blueprint $table) {
                $table->foreignId('paid_now_account_id')->nullable()->index()->constrained('accounts');
            });
            DB::table($invoices)->whereNotNull('paid_now_method_id')->update([
                'paid_now_account_id' => DB::raw('(select account_id from payment_methods where payment_methods.id = '.$invoices.'.paid_now_method_id)'),
            ]);
        }
    }

    public function down(): void
    {
        foreach (['sales_invoices', 'purchase_invoices'] as $invoices) {
            Schema::table($invoices, fn (Blueprint $table) => $table->dropConstrainedForeignId('paid_now_account_id'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sales order's own design (Aga, 2027-01-02): when the customer wants the goods, goods given free, a referral
 * code, a deposit paid before the goods arrive, and closing an order whose rest isn't wanted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('deliver_in', 20)->nullable();
            $table->foreignId('sales_person_id')->nullable()->index()->constrained('sales_persons');
            $table->string('referral_code', 140)->nullable();
            $table->foreignId('referral_code_id')->nullable()->index()->constrained('referral_codes');
            $table->decimal('referral_discount', 21, 3)->default(0);
            $table->string('approved_for', 64)->nullable();
            $table->foreignId('paid_now_method_id')->nullable()->index()->constrained('payment_methods');
            $table->decimal('paid_now_amount', 21, 3)->nullable();
            $table->string('closed_reason', 60)->nullable()->index();
            $table->string('closed_deposit', 20)->nullable();
        });
        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->decimal('free_qty', 21, 9)->nullable();
            $table->foreignId('free_uom_id')->nullable()->index()->constrained('uoms');
            $table->boolean('is_given_free')->default(false);
        });
        // What an invoice takes off for the deposit paid on its order.
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->decimal('deposit_amount', 21, 3)->default(0));
        // A deposit in another currency: amount is in the invoice's, this is what it took from the payment, in the company's.
        Schema::table('credit_allocations', fn (Blueprint $table) => $table->decimal('source_amount', 21, 3)->nullable());
        // Money paid back to a customer: the payment it gives back.
        Schema::table('payment_entries', fn (Blueprint $table) => $table->unsignedBigInteger('refund_of_id')->nullable()->index());

        // Until now the day was always typed.
        DB::table('sales_orders')->whereNotNull('delivery_date')->update(['deliver_in' => 'On a date']);
    }

    public function down(): void
    {
        Schema::table('payment_entries', fn (Blueprint $table) => $table->dropColumn('refund_of_id'));
        Schema::table('credit_allocations', fn (Blueprint $table) => $table->dropColumn('source_amount'));
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->dropColumn('deposit_amount'));
        Schema::table('sales_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('free_uom_id');
            $table->dropColumn(['free_qty', 'is_given_free']);
        });
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_person_id');
            $table->dropConstrainedForeignId('referral_code_id');
            $table->dropConstrainedForeignId('paid_now_method_id');
            $table->dropColumn(['deliver_in', 'referral_code', 'referral_discount', 'approved_for', 'paid_now_amount', 'closed_reason', 'closed_deposit']);
        });
    }
};

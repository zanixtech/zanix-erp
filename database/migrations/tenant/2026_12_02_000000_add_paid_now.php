<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Paid now" on invoices (spec §6.1): the invoice names how it was paid and
 * Zanix makes the Payment itself, remembering which invoice it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_invoices', 'purchase_invoices'] as $invoices) {
            Schema::table($invoices, function (Blueprint $table) {
                $table->foreignId('paid_now_method_id')->nullable()->index()->constrained('payment_methods');
                $table->decimal('paid_now_amount', 21, 3)->nullable();
            });
        }
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->string('paid_with_type', 64)->nullable();
            $table->unsignedBigInteger('paid_with_id')->nullable();
            $table->string('paid_with', 140)->nullable();
            $table->index(['paid_with_type', 'paid_with_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_entries', fn (Blueprint $table) => $table->dropColumn(['paid_with_type', 'paid_with_id', 'paid_with']));
        foreach (['sales_invoices', 'purchase_invoices'] as $invoices) {
            Schema::table($invoices, function (Blueprint $table) {
                $table->dropConstrainedForeignId('paid_now_method_id');
                $table->dropColumn('paid_now_amount');
            });
        }
    }
};

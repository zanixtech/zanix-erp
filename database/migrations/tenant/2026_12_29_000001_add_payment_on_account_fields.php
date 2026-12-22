<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment on account (spec §6.3): a payment's invoice rows show each invoice's
 * total and currency, and the payment shows the party's outstanding balance and
 * open invoices when it was made. Additive: every column is nullable, existing
 * rows are filled from their invoices, and nothing posted or owed changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_entry_references', function (Blueprint $table) {
            $table->decimal('invoice_total', 21, 3)->nullable();
            $table->foreignId('currency_id')->nullable()->index()->constrained('currencies');
        });
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->decimal('party_outstanding', 21, 3)->nullable();
            $table->integer('open_invoices')->nullable();
        });

        // Existing rows: their invoice's total and currency (shown only; no amount changes).
        foreach (['sales_invoice' => 'sales_invoices', 'purchase_invoice' => 'purchase_invoices'] as $type => $invoices) {
            DB::statement("update payment_entry_references r set invoice_total = i.grand_total, currency_id = i.currency_id
                from {$invoices} i where r.reference_type = ? and r.reference_id = i.id", [$type]);
        }
    }

    public function down(): void
    {
        Schema::table('payment_entries', function (Blueprint $table) {
            $table->dropColumn(['party_outstanding', 'open_invoices']);
        });
        Schema::table('payment_entry_references', function (Blueprint $table) {
            $table->dropConstrainedForeignId('currency_id');
            $table->dropColumn('invoice_total');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Adjustment (a client, through Aga, 2026-12-30): what a customer owes
 * raised or lowered without an invoice, with the reason and the account it goes to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_adjustments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('customer_id')->index()->constrained('customers');
            $table->date('posting_date')->index();
            $table->string('direction', 40)->index();
            $table->decimal('amount', 21, 3)->default(0);
            $table->string('reason', 40)->index();
            $table->foreignId('account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->foreignId('receivable_account_id')->nullable()->index()->constrained('accounts');
            $table->decimal('balance_before', 21, 3)->default(0);
            $table->decimal('balance_after', 21, 3)->default(0);
            // They owe more: what of it is still owed. They owe less: what of it was used on invoices.
            $table->decimal('outstanding_amount', 21, 3)->default(0);
            $table->decimal('credit_used', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_adjustments');
    }
};

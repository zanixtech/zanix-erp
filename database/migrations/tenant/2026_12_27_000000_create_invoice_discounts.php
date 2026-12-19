<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A discount given on a sales invoice after it was submitted ("Give Discount",
 * as on NLD): the discount account takes it and what the customer owes drops;
 * the invoice itself stays as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('sales_invoice_id')->index()->constrained('sales_invoices');
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->date('posting_date')->index();
            $table->decimal('amount', 21, 3)->default(0);
            $table->foreignId('currency_id')->nullable()->index()->constrained('currencies');
            $table->decimal('conversion_rate', 21, 9)->default(1);
            $table->decimal('base_amount', 21, 3)->default(0);
            $table->foreignId('discount_account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_discounts');
    }
};

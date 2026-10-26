<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales and purchase returns (spec §6.3): goods back, with a refund or credit kept on the account. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_invoice_items', 'purchase_invoice_items'] as $rows) {
            Schema::table($rows, fn (Blueprint $table) => $table->decimal('returned_qty', 21, 6)->default(0));
        }

        foreach (['sales_returns' => ['customer_id', 'customers', 'sales_invoices'], 'purchase_returns' => ['supplier_id', 'suppliers', 'purchase_invoices']] as $returns => [$party, $parties, $invoices]) {
            Schema::create($returns, function (Blueprint $table) use ($party, $parties, $invoices) {
                $table->id();
                $table->string('name', 140)->unique();
                $table->foreignId('company_id')->index()->constrained();
                $table->foreignId($party)->index()->constrained($parties);
                $table->foreignId('return_against_id')->index()->constrained($invoices);
                $table->date('posting_date')->index();
                $table->string('refund_mode', 30)->default('Credit on account')->index();
                $table->foreignId('payment_method_id')->nullable()->index()->constrained('payment_methods');
                $table->boolean('update_stock')->default(true);
                $table->foreignId('set_warehouse_id')->nullable()->index()->constrained('warehouses');
                $table->foreignId('currency_id')->index()->constrained('currencies');
                $table->decimal('conversion_rate', 21, 9)->default(1);
                $table->foreignId('price_list_id')->nullable()->index()->constrained('price_lists');
                $table->foreignId('tax_template_id')->nullable()->index()->constrained('tax_templates');
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                $table->decimal('total_qty', 21, 6)->default(0);
                $table->decimal('total', 21, 3)->default(0);
                $table->decimal('net_total', 21, 3)->default(0);
                $table->decimal('total_taxes', 21, 3)->default(0);
                $table->decimal('grand_total', 21, 3)->default(0);
                $table->decimal('base_grand_total', 21, 3)->default(0);
                $table->decimal('applied_to_invoice', 21, 3)->default(0);
                $table->string('status', 30)->default('Draft')->index();
                $table->text('remarks')->nullable();
                $table->unsignedSmallInteger('docstatus')->default(0)->index();
                $table->foreignId('amended_from')->nullable()->index();
                $table->timestamps();
            });
        }

        foreach (['sales_return_items', 'purchase_return_items'] as $rows) {
            Schema::create($rows, function (Blueprint $table) {
                $table->id();
                $table->string('parent_type', 64);
                $table->unsignedBigInteger('parent_id');
                $table->string('parent_field', 64);
                $table->unsignedInteger('idx');
                $table->foreignId('item_id')->index()->constrained('items');
                $table->string('item_name', 140)->nullable();
                $table->decimal('qty', 21, 6)->nullable();
                $table->foreignId('uom_id')->nullable()->index()->constrained('uoms');
                $table->decimal('conversion_factor', 21, 9)->nullable();
                $table->decimal('stock_qty', 21, 6)->nullable();
                $table->decimal('price_list_rate', 21, 3)->nullable();
                $table->decimal('discount_percentage', 21, 9)->nullable();
                $table->decimal('rate', 21, 3)->nullable();
                $table->decimal('amount', 21, 3)->nullable();
                $table->decimal('net_amount', 21, 3)->nullable();
                $table->foreignId('account_id')->nullable()->index()->constrained('accounts');
                $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
                $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
                $table->text('serial_nos')->nullable();
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                $table->unsignedBigInteger('invoice_detail_id')->nullable()->index();
                $table->timestamps();
                $table->index(['parent_type', 'parent_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_return_items', 'sales_return_items', 'purchase_returns', 'sales_returns'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['sales_invoice_items', 'purchase_invoice_items'] as $rows) {
            Schema::table($rows, fn (Blueprint $table) => $table->dropColumn('returned_qty'));
        }
    }
};

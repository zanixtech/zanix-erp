<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The selling chain (spec §6.3): Quotation → Sales Order → Delivery Note → Sales Invoice, linked row by row. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('uses_delivery_notes')->default(false);
        });

        foreach (['quotations', 'sales_orders', 'delivery_notes'] as $documents) {
            Schema::create($documents, function (Blueprint $table) use ($documents) {
                $table->id();
                $table->string('name', 140)->unique();
                $table->foreignId('company_id')->index()->constrained();
                $table->foreignId('customer_id')->index()->constrained('customers');
                $table->date('posting_date')->index();
                if ($documents === 'quotations') {
                    $table->date('valid_till')->nullable();
                }
                if ($documents === 'sales_orders') {
                    $table->date('delivery_date')->nullable()->index();
                    $table->decimal('per_delivered', 21, 3)->default(0);
                }
                if ($documents !== 'quotations') {
                    $table->decimal('per_billed', 21, 3)->default(0);
                    $table->foreignId('set_warehouse_id')->nullable()->index()->constrained('warehouses');
                }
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
                $table->string('status', 30)->default('Draft')->index();
                $table->text('remarks')->nullable();
                $table->unsignedSmallInteger('docstatus')->default(0)->index();
                $table->foreignId('amended_from')->nullable()->index();
                $table->timestamps();
            });
        }

        foreach (['quotation_items', 'sales_order_items', 'delivery_note_items'] as $rows) {
            Schema::create($rows, function (Blueprint $table) use ($rows) {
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
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                if ($rows !== 'quotation_items') {
                    $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
                    $table->decimal('billed_qty', 21, 6)->default(0);
                }
                if ($rows === 'sales_order_items') {
                    $table->decimal('delivered_qty', 21, 6)->default(0);
                    $table->unsignedBigInteger('quotation_detail_id')->nullable()->index();
                }
                if ($rows === 'delivery_note_items') {
                    $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
                    $table->text('serial_nos')->nullable();
                    $table->unsignedBigInteger('so_detail_id')->nullable()->index();
                }
                $table->timestamps();
                $table->index(['parent_type', 'parent_id']);
            });
        }

        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('so_detail_id')->nullable()->index();
            $table->unsignedBigInteger('dn_detail_id')->nullable()->index();
            $table->unsignedBigInteger('quotation_detail_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoice_items', fn (Blueprint $table) => $table->dropColumn(['so_detail_id', 'dn_detail_id', 'quotation_detail_id']));
        foreach (['delivery_note_items', 'sales_order_items', 'quotation_items', 'delivery_notes', 'sales_orders', 'quotations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('uses_delivery_notes'));
    }
};

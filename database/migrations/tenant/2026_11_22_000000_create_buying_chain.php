<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The buying chain (spec §6.3): Purchase Request → Purchase Order → Purchase Receipt → Purchase Invoice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('uses_purchase_receipts')->default(false);
            $table->foreignId('stock_received_not_billed_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->date('posting_date')->index();
            $table->date('required_by')->nullable()->index();
            $table->foreignId('set_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('per_ordered', 21, 3)->default(0);
            $table->string('status', 30)->default('Draft')->index();
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('purchase_request_items', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('item_id')->index()->constrained('items');
            $table->string('item_name', 140)->nullable();
            $table->decimal('qty', 21, 6)->nullable();
            $table->foreignId('uom_id')->nullable()->index()->constrained('uoms');
            $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('ordered_qty', 21, 6)->default(0);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        foreach (['purchase_orders', 'purchase_receipts'] as $documents) {
            Schema::create($documents, function (Blueprint $table) use ($documents) {
                $table->id();
                $table->string('name', 140)->unique();
                $table->foreignId('company_id')->index()->constrained();
                $table->foreignId('supplier_id')->index()->constrained('suppliers');
                $table->date('posting_date')->index();
                if ($documents === 'purchase_orders') {
                    $table->date('schedule_date')->nullable()->index();
                    $table->decimal('per_received', 21, 3)->default(0);
                }
                $table->decimal('per_billed', 21, 3)->default(0);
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
                $table->string('status', 30)->default('Draft')->index();
                $table->text('remarks')->nullable();
                $table->unsignedSmallInteger('docstatus')->default(0)->index();
                $table->foreignId('amended_from')->nullable()->index();
                $table->timestamps();
            });
        }

        foreach (['purchase_order_items', 'purchase_receipt_items'] as $rows) {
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
                $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                $table->decimal('billed_qty', 21, 6)->default(0);
                if ($rows === 'purchase_order_items') {
                    $table->decimal('received_qty', 21, 6)->default(0);
                    $table->unsignedBigInteger('mr_detail_id')->nullable()->index();
                } else {
                    $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
                    $table->text('serial_nos')->nullable();
                    $table->unsignedBigInteger('po_detail_id')->nullable()->index();
                    $table->decimal('base_net_amount', 21, 3)->nullable(); // what the receipt booked, for the invoice to clear
                }
                $table->timestamps();
                $table->index(['parent_type', 'parent_id']);
            });
        }

        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('po_detail_id')->nullable()->index();
            $table->unsignedBigInteger('pr_detail_id')->nullable()->index();
        });

        $roles = ['standard' => '2170', 'iraqi_unified' => '23263'];
        foreach (DB::table('companies')->whereNotNull('chart_template')->get(['id', 'chart_template']) as $company) {
            if ($number = $roles[$company->chart_template] ?? null) {
                DB::table('companies')->where('id', $company->id)->update([
                    'stock_received_not_billed_account_id' => DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $number])->value('id'),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('purchase_invoice_items', fn (Blueprint $table) => $table->dropColumn(['po_detail_id', 'pr_detail_id']));
        foreach (['purchase_receipt_items', 'purchase_order_items', 'purchase_receipts', 'purchase_orders', 'purchase_request_items', 'purchase_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_received_not_billed_account_id');
            $table->dropColumn('uses_purchase_receipts');
        });
    }
};

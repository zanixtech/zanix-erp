<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The stock ledger (spec §6.2): every movement of an item in a warehouse with
 * its quantity and value after it, the current balance per item and warehouse,
 * and the Stock Entry document (receipts, issues, transfers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('default_inventory_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('stock_adjustment_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('default_cogs_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        Schema::create('stock_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->date('posting_date');
            $table->string('voucher_type', 64);
            $table->unsignedBigInteger('voucher_id');
            $table->string('voucher_no', 140)->index();
            $table->unsignedBigInteger('voucher_detail_id')->nullable();
            $table->decimal('actual_qty', 21, 6);
            $table->decimal('incoming_rate', 21, 9)->nullable();
            $table->decimal('qty_after_transaction', 21, 6)->default(0);
            $table->decimal('valuation_rate', 21, 9)->default(0);
            $table->decimal('stock_value', 21, 3)->default(0);
            $table->decimal('stock_value_difference', 21, 3)->default(0);
            $table->jsonb('stock_queue')->nullable();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts');
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers');
            $table->boolean('is_cancelled')->default(false);
            $table->timestamps();
            $table->index(['item_id', 'warehouse_id', 'posting_date', 'id']);
            $table->index(['voucher_type', 'voucher_id']);
            $table->index(['company_id', 'posting_date']);
        });

        Schema::create('bins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('warehouse_id')->index()->constrained('warehouses');
            $table->decimal('actual_qty', 21, 6)->default(0);
            $table->decimal('valuation_rate', 21, 9)->default(0);
            $table->decimal('stock_value', 21, 3)->default(0);
            $table->timestamps();
            $table->unique(['item_id', 'warehouse_id']);
        });

        Schema::create('stock_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('stock_entry_type', 40)->index();
            $table->date('posting_date')->index();
            $table->foreignId('from_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('to_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('total_value', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('stock_entry_details', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('item_id')->index()->constrained('items');
            $table->foreignId('s_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('t_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('qty', 21, 6)->nullable();
            $table->foreignId('uom_id')->nullable()->index()->constrained('uoms');
            $table->decimal('conversion_factor', 21, 9)->nullable();
            $table->decimal('transfer_qty', 21, 6)->nullable();
            $table->decimal('basic_rate', 21, 9)->nullable();
            $table->decimal('amount', 21, 3)->nullable();
            $table->foreignId('expense_account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        // Companies set up before this release: their chart's stock accounts.
        $roles = ['standard' => ['1140', '5950', '5100'], 'iraqi_unified' => ['13171', '1326812', '3641']];
        foreach (DB::table('companies')->whereNotNull('chart_template')->get(['id', 'chart_template']) as $company) {
            [$inventory, $adjustment, $cogs] = $roles[$company->chart_template] ?? [null, null, null];
            $find = fn (?string $n) => $n ? DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $n])->value('id') : null;
            DB::table('companies')->where('id', $company->id)->update([
                'default_inventory_account_id' => $find($inventory), 'stock_adjustment_account_id' => $find($adjustment), 'default_cogs_account_id' => $find($cogs),
            ]);
        }
    }

    public function down(): void
    {
        foreach (['stock_entry_details', 'stock_entries', 'bins', 'stock_ledger_entries'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_cogs_account_id');
            $table->dropConstrainedForeignId('stock_adjustment_account_id');
            $table->dropConstrainedForeignId('default_inventory_account_id');
        });
    }
};

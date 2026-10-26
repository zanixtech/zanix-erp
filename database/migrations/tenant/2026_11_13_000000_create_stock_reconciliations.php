<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stock counts and opening stock (spec §6.2: counts adjust stock automatically). */
return new class extends Migration
{
    public function up(): void
    {
        // A count sets the quantity (and optionally the rate) at its date, whatever came before.
        Schema::table('stock_ledger_entries', function (Blueprint $table) {
            $table->decimal('reconcile_qty', 21, 6)->nullable();
            $table->decimal('reconcile_rate', 21, 9)->nullable();
        });

        Schema::create('stock_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('purpose', 20)->default('Stock Count')->index();
            $table->date('posting_date')->index();
            $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('difference_account_id')->nullable()->index()->constrained('accounts');
            $table->decimal('difference_amount', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('stock_reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('item_id')->index()->constrained('items');
            $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('qty', 21, 6)->nullable();
            $table->decimal('valuation_rate', 21, 9)->nullable();
            $table->decimal('current_qty', 21, 6)->nullable();
            $table->decimal('current_valuation_rate', 21, 9)->nullable();
            $table->decimal('amount_difference', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('opening_stock_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });
        foreach (DB::table('companies')->where('chart_template', 'standard')->get(['id']) as $company) {
            DB::table('companies')->where('id', $company->id)->update([
                'opening_stock_account_id' => DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => '3900'])->value('id'),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropConstrainedForeignId('opening_stock_account_id'));
        Schema::dropIfExists('stock_reconciliation_items');
        Schema::dropIfExists('stock_reconciliations');
        Schema::table('stock_ledger_entries', fn (Blueprint $table) => $table->dropColumn(['reconcile_qty', 'reconcile_rate']));
    }
};

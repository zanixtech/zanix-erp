<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The Payment document (spec §6.1): money in and out, against invoices, in any mix of currencies. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('exchange_gain_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('exchange_loss_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        Schema::create('payment_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('payment_type', 20)->index(); // Receive or Pay
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->foreignId('supplier_id')->nullable()->index()->constrained('suppliers');
            $table->date('posting_date')->index();
            $table->string('reference_no', 140)->nullable()->index();
            $table->date('reference_date')->nullable();
            $table->decimal('total_paid', 21, 3)->default(0);
            $table->decimal('withholding_amount', 21, 3)->default(0);
            $table->decimal('total_allocated', 21, 3)->default(0);
            $table->decimal('unallocated_amount', 21, 3)->default(0);
            $table->decimal('exchange_difference', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('payment_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('payment_method_id')->index()->constrained('payment_methods');
            $table->decimal('amount', 21, 3)->nullable();
            $table->foreignId('currency_id')->nullable()->index()->constrained('currencies');
            $table->decimal('exchange_rate', 21, 9)->nullable();
            $table->decimal('base_amount', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('payment_entry_references', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->string('reference_type', 64)->nullable();
            $table->string('reference_name', 140)->index();
            $table->unsignedBigInteger('reference_id')->nullable()->index();
            $table->decimal('outstanding', 21, 3)->nullable();
            $table->decimal('allocated_amount', 21, 3)->nullable();
            $table->decimal('invoice_rate', 21, 9)->nullable();
            $table->decimal('base_allocated', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        $roles = ['standard' => ['5800', '5800', '1110'], 'iraqi_unified' => ['4355', '3355', '1343']];
        foreach (DB::table('companies')->whereNotNull('chart_template')->get(['id', 'chart_template']) as $company) {
            [$gain, $loss, $cash] = $roles[$company->chart_template] ?? [null, null, null];
            $find = fn (?string $n) => $n ? DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $n])->value('id') : null;
            DB::table('companies')->where('id', $company->id)->update(['exchange_gain_account_id' => $find($gain), 'exchange_loss_account_id' => $find($loss)]);
            if ($find($cash) && ! DB::table('payment_methods')->where('company_id', $company->id)->exists()) {
                DB::table('payment_methods')->insert(['company_id' => $company->id, 'method_name' => 'Cash', 'account_id' => $find($cash), 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_entry_references');
        Schema::dropIfExists('payment_entry_lines');
        Schema::dropIfExists('payment_entries');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exchange_loss_account_id');
            $table->dropConstrainedForeignId('exchange_gain_account_id');
        });
    }
};

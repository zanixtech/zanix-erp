<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Post-dated cheques received and issued (spec §6.1). A cheque is a Payment
 * line with a cheque number: it waits in the company's cheques account until
 * it clears into the bank, or bounces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('cheques_received_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('cheques_issued_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        Schema::table('payment_entry_lines', function (Blueprint $table) {
            $table->string('cheque_no', 140)->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('cheque_bank', 140)->nullable();
        });

        Schema::create('cheques', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->string('direction', 20)->index();
            $table->string('cheque_no', 140)->index();
            $table->date('cheque_date')->index();
            $table->string('cheque_bank', 140)->nullable();
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->foreignId('supplier_id')->nullable()->index()->constrained('suppliers');
            $table->decimal('amount', 21, 3);
            $table->foreignId('payment_entry_id')->index()->constrained('payment_entries');
            $table->unsignedBigInteger('payment_line_id')->index();
            $table->foreignId('payment_method_id')->index()->constrained('payment_methods');
            $table->string('status', 20)->index();
            $table->date('cleared_date')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
        });

        // Companies on a chart Zanix knows get its cheques accounts.
        $roles = ['standard' => ['1135', '2115'], 'iraqi_unified' => ['13441', '23224']];
        foreach (DB::table('companies')->whereNotNull('chart_template')->get(['id', 'chart_template']) as $company) {
            if ([$received, $issued] = $roles[$company->chart_template] ?? [null, null]) {
                $account = fn (string $number) => DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $number])->value('id');
                DB::table('companies')->where('id', $company->id)->update(['cheques_received_account_id' => $account($received), 'cheques_issued_account_id' => $account($issued)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cheques');
        Schema::table('payment_entry_lines', fn (Blueprint $table) => $table->dropColumn(['cheque_no', 'cheque_date', 'cheque_bank']));
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cheques_received_account_id');
            $table->dropConstrainedForeignId('cheques_issued_account_id');
        });
    }
};

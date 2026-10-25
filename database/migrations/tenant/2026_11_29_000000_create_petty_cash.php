<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Petty cash (spec §6.1): small cash boxes per employee or branch, each on
 * its own cash account, spent through vouchers and topped up from the main
 * cash or bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('petty_cash_boxes', function (Blueprint $table) {
            $table->id();
            $table->string('box_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->string('custodian', 140)->nullable();
            $table->foreignId('branch_id')->nullable()->index()->constrained('branches');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->decimal('float_amount', 21, 3)->nullable();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'box_name']);
            $table->unique('account_id');
        });

        Schema::create('petty_cash_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('petty_cash_box_id')->index()->constrained('petty_cash_boxes');
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->date('posting_date')->index();
            $table->string('paid_to', 140)->nullable()->index();
            $table->decimal('total', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('petty_cash_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('account_id')->nullable()->index()->constrained('accounts');
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 21, 3)->nullable();
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        // Iraqi chart: cheques received wait in 13441 صكوك وحوالات قيد التحصيل (cheques under collection), not 13224,
        // for companies that haven't taken a cheque yet.
        foreach (DB::table('companies')->where('chart_template', 'iraqi_unified')->get(['id', 'cheques_received_account_id']) as $company) {
            $account = fn (string $number) => DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $number])->value('id');
            if ($company->cheques_received_account_id && (int) $company->cheques_received_account_id === (int) $account('13224')
                && ! DB::table('cheques')->where(['company_id' => $company->id, 'direction' => 'Received'])->exists() && $account('13441')) {
                DB::table('companies')->where('id', $company->id)->update(['cheques_received_account_id' => $account('13441')]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_expenses');
        Schema::dropIfExists('petty_cash_vouchers');
        Schema::dropIfExists('petty_cash_boxes');
    }
};

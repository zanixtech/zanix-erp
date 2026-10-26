<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stock-count surpluses can go to their own account (Iraqi chart: 232682 فروقات مخزنية, credit side). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('stock_surplus_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        foreach (DB::table('companies')->where('chart_template', 'iraqi_unified')->get(['id']) as $company) {
            DB::table('companies')->where('id', $company->id)->update([
                'stock_surplus_account_id' => DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => '232682'])->value('id'),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropConstrainedForeignId('stock_surplus_account_id'));
    }
};

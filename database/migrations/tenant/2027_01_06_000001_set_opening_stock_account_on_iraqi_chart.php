<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Companies on the Iraqi chart had no opening stock account, so their first
 * stock count for opening stock was refused. They get 2631 الفائض المتراكم
 * (accumulated surplus), as new companies do; one chosen already is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('companies')->where('chart_template', 'iraqi_unified')->whereNull('opening_stock_account_id')->pluck('id') as $companyId) {
            $account = DB::table('accounts')->where(['company_id' => $companyId, 'account_number' => '2631', 'root_type' => 'Equity', 'is_group' => false, 'is_enabled' => true])->value('id');
            if ($account) {
                DB::table('companies')->where('id', $companyId)->update(['opening_stock_account_id' => $account]);
            }
        }
    }

    public function down(): void
    {
        // The account stays: it can't be told apart from one the company chose.
    }
};

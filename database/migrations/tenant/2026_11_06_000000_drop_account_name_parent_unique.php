<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Account numbers identify accounts; names may repeat. The official Iraqi
 * unified chart has two accounts with the same name under 391211
 * (3912111 and 3912112), and it is installed exactly as published.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('drop index if exists accounts_company_name_parent_unique');
    }

    public function down(): void
    {
        DB::statement('create unique index accounts_company_name_parent_unique on accounts (company_id, parent_account_id, account_name)');
    }
};

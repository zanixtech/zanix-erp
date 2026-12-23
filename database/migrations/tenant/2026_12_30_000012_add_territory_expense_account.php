<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A territory's expense account per company (spec §6.3, Hunar, 2026-12-23): the
 * default for its purchase invoice lines of items that don't keep stock, when
 * neither the line nor the item chooses one, so each shop's expenses stay apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('territory_accounts', fn (Blueprint $table) => $table->foreignId('expense_account_id')->nullable()->index()->constrained('accounts'));
    }

    public function down(): void
    {
        Schema::table('territory_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('expense_account_id'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier-side accounts per territory (spec §6.3, Hunar, 2026-12-23): two shops
 * in one company keep their supplier debts apart. A territory gets a payable
 * account per company; suppliers get a territory; purchase invoices, purchase
 * returns and payments get a territory and keep the payable account they were
 * posted to (ERPNext's "Credit To").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('territory_accounts', fn (Blueprint $table) => $table->foreignId('payable_account_id')->nullable()->index()->constrained('accounts'));
        Schema::table('suppliers', fn (Blueprint $table) => $table->foreignId('territory_id')->nullable()->index()->constrained('territories'));
        foreach (['purchase_invoices', 'purchase_returns', 'payment_entries'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('territory_id')->nullable()->index()->constrained('territories');
                $table->foreignId('payable_account_id')->nullable()->index()->constrained('accounts');
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_invoices', 'purchase_returns', 'payment_entries'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('territory_id');
                $table->dropConstrainedForeignId('payable_account_id');
            });
        }
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropConstrainedForeignId('territory_id'));
        Schema::table('territory_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('payable_account_id'));
    }
};

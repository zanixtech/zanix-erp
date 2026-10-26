<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS sales (spec §6.4): each till sale or refund carries the till's own id
 * for it, so sending it twice (a double click, or an offline sale synced
 * again) never makes two; and what the till took, for the credit check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->uuid('pos_client_id')->nullable()->unique();
            $table->decimal('pos_paid_amount', 21, 3)->nullable();
        });
        Schema::table('sales_returns', fn (Blueprint $table) => $table->uuid('pos_client_id')->nullable()->unique());
    }

    public function down(): void
    {
        Schema::table('sales_returns', fn (Blueprint $table) => $table->dropColumn('pos_client_id'));
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->dropColumn(['pos_client_id', 'pos_paid_amount']));
    }
};

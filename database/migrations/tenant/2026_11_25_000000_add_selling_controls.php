<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Selling controls (spec §6.3): a maximum discount per role, managers who
 * approve overrides with a PIN (bigger discounts, credit limits, refunds),
 * and who approved each document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->decimal('max_discount', 21, 9)->nullable();
            $table->boolean('can_approve')->default(false);
        });

        Schema::table('users', fn (Blueprint $table) => $table->string('approval_pin')->nullable());

        foreach (['quotations', 'sales_orders', 'sales_invoices', 'sales_returns'] as $documents) {
            Schema::table($documents, function (Blueprint $table) {
                $table->string('approval_pin', 140)->nullable(); // always cleared: the PIN is checked, never kept
                $table->foreignId('approved_by_id')->nullable()->index()->constrained('users');
                $table->string('approved_by', 140)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['quotations', 'sales_orders', 'sales_invoices', 'sales_returns'] as $documents) {
            Schema::table($documents, function (Blueprint $table) {
                $table->dropConstrainedForeignId('approved_by_id');
                $table->dropColumn(['approval_pin', 'approved_by']);
            });
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('approval_pin'));
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn(['max_discount', 'can_approve']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points for retail customers (spec §6.3): earned on invoices, spent
 * on later ones, expiring after a while. Each earning is one ledger row whose
 * points are used up oldest first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_programs', function (Blueprint $table) {
            $table->id();
            $table->string('program_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->decimal('amount_per_point', 21, 3);
            $table->decimal('point_value', 21, 3);
            $table->unsignedInteger('expiry_days')->nullable();
            $table->foreignId('expense_account_id')->index()->constrained('accounts');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'program_name']);
        });
        Schema::table('customers', fn (Blueprint $table) => $table->foreignId('loyalty_program_id')->nullable()->index()->constrained('loyalty_programs'));
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->unsignedInteger('redeem_points')->nullable();
            $table->decimal('loyalty_amount', 21, 3)->default(0);
            $table->unsignedInteger('loyalty_points')->default(0);
            $table->integer('loyalty_balance')->nullable();
        });
        Schema::create('loyalty_point_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('customer_id')->index()->constrained('customers');
            $table->foreignId('loyalty_program_id')->index()->constrained('loyalty_programs');
            $table->string('voucher_type', 64);
            $table->unsignedBigInteger('voucher_id');
            $table->string('voucher_no', 140);
            $table->date('posting_date');
            $table->integer('points');
            $table->integer('used')->default(0);
            $table->date('expiry_date')->nullable();
            $table->jsonb('consumed')->nullable();
            $table->boolean('is_cancelled')->default(false);
            $table->timestamps();
            $table->index(['voucher_type', 'voucher_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_point_entries');
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->dropColumn(['redeem_points', 'loyalty_amount', 'loyalty_points', 'loyalty_balance']));
        Schema::table('customers', fn (Blueprint $table) => $table->dropConstrainedForeignId('loyalty_program_id'));
        Schema::dropIfExists('loyalty_programs');
    }
};

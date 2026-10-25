<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer who is also a supplier, linked for one net balance; and the
 * transfer fee an exchange office or bank charges on a payment (spec §6.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->foreignId('linked_supplier_id')->nullable()->unique()->constrained('suppliers')->nullOnDelete());
        Schema::table('payment_methods', fn (Blueprint $table) => $table->foreignId('fee_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete());
        Schema::table('payment_entry_lines', function (Blueprint $table) {
            $table->decimal('fee', 21, 3)->nullable();
            $table->decimal('base_fee', 21, 3)->nullable();
        });
        Schema::table('payment_entries', fn (Blueprint $table) => $table->decimal('total_fees', 21, 3)->default(0));
    }

    public function down(): void
    {
        Schema::table('payment_entries', fn (Blueprint $table) => $table->dropColumn('total_fees'));
        Schema::table('payment_entry_lines', fn (Blueprint $table) => $table->dropColumn(['fee', 'base_fee']));
        Schema::table('payment_methods', fn (Blueprint $table) => $table->dropConstrainedForeignId('fee_account_id'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropConstrainedForeignId('linked_supplier_id'));
    }
};

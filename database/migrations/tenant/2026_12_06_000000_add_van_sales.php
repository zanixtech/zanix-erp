<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Van sales (spec §6.3): a sales van is a warehouse with its rep, the cash
 * method its collections go to, and the warehouse it loads from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->boolean('is_van')->default(false)->index();
            $table->string('sales_rep', 140)->nullable();
            $table->foreignId('van_payment_method_id')->nullable()->index()->constrained('payment_methods');
            $table->foreignId('load_from_warehouse_id')->nullable()->index()->constrained('warehouses');
        });
    }

    public function down(): void
    {
        Schema::table('warehouses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('van_payment_method_id');
            $table->dropConstrainedForeignId('load_from_warehouse_id');
            $table->dropColumn(['is_van', 'sales_rep']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Transfers through an in-transit warehouse, confirmed by the receiving side (spec §6.2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_entries', function (Blueprint $table) {
            $table->boolean('add_to_transit')->default(false);
            $table->foreignId('transit_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('outgoing_stock_entry_id')->nullable()->index()->constrained('stock_entries');
            $table->string('transit_status', 20)->nullable()->index();
        });

        Schema::table('stock_entry_details', function (Blueprint $table) {
            $table->foreignId('final_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->decimal('received_qty', 21, 6)->default(0);
            $table->unsignedBigInteger('against_detail_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('stock_entry_details', function (Blueprint $table) {
            $table->dropColumn('against_detail_id');
            $table->dropColumn('received_qty');
            $table->dropConstrainedForeignId('final_warehouse_id');
        });
        Schema::table('stock_entries', function (Blueprint $table) {
            $table->dropColumn('transit_status');
            $table->dropConstrainedForeignId('outgoing_stock_entry_id');
            $table->dropConstrainedForeignId('transit_warehouse_id');
            $table->dropColumn('add_to_transit');
        });
    }
};

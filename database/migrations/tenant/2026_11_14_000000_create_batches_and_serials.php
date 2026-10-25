<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Batch and serial numbers with expiry dates (spec §6.2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_no', 140)->index();
            $table->foreignId('item_id')->index()->constrained('items');
            $table->date('manufacturing_date')->nullable();
            $table->date('expiry_date')->nullable()->index();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['item_id', 'batch_no']);
        });

        Schema::create('serial_nos', function (Blueprint $table) {
            $table->id();
            $table->string('serial_no', 140)->index();
            $table->foreignId('item_id')->index()->constrained('items');
            $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
            $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->string('status', 20)->default('Active')->index();
            $table->timestamps();
            $table->unique(['item_id', 'serial_no']);
        });

        // Where each serial went: its location on any date is its last move up to that date.
        Schema::create('serial_no_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_no_id')->constrained('serial_nos');
            $table->foreignId('stock_ledger_entry_id')->constrained('stock_ledger_entries');
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->date('posting_date');
            $table->smallInteger('direction'); // 1 in, -1 out
            $table->boolean('is_cancelled')->default(false);
            $table->index(['serial_no_id', 'posting_date', 'id']);
        });

        Schema::table('stock_ledger_entries', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
        });

        Schema::table('stock_entry_details', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
            $table->text('serial_nos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_entry_details', function (Blueprint $table) {
            $table->dropConstrainedForeignId('batch_id');
            $table->dropColumn('serial_nos');
        });
        Schema::table('stock_ledger_entries', fn (Blueprint $table) => $table->dropConstrainedForeignId('batch_id'));
        Schema::dropIfExists('serial_no_moves');
        Schema::dropIfExists('serial_nos');
        Schema::dropIfExists('batches');
    }
};

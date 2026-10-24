<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventory masters (spec §6.2): units, item groups, warehouses, items with barcodes and unit conversions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uoms', function (Blueprint $table) {
            $table->id();
            $table->string('uom_name', 140)->unique();
            $table->boolean('must_be_whole_number')->default(false);
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('item_groups', function (Blueprint $table) {
            $table->id();
            $table->string('item_group_name', 140)->unique();
            $table->foreignId('parent_item_group_id')->nullable()->index()->constrained('item_groups');
            $table->boolean('is_group')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('warehouse_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('parent_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->boolean('is_group')->default(false)->index();
            $table->boolean('is_transit')->default(false)->index();
            $table->foreignId('branch_id')->nullable()->index()->constrained();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'warehouse_name']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique(); // the item code
            $table->string('item_name', 140)->index();
            $table->foreignId('item_group_id')->index()->constrained('item_groups');
            $table->foreignId('stock_uom_id')->index()->constrained('uoms');
            $table->boolean('is_stock_item')->default(true)->index();
            $table->string('valuation_method', 20)->nullable();
            $table->boolean('has_batch_no')->default(false);
            $table->boolean('has_serial_no')->default(false);
            $table->text('description')->nullable();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('item_barcodes', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->string('barcode', 140)->unique();
            $table->string('barcode_type', 20)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('item_uoms', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('uom_id')->index()->constrained('uoms');
            $table->decimal('conversion_factor', 21, 9);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('stock_valuation_method', 20)->default('FIFO');
            $table->boolean('allow_negative_stock')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['stock_valuation_method', 'allow_negative_stock']));
        foreach (['item_uoms', 'item_barcodes', 'items', 'warehouses', 'item_groups', 'uoms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

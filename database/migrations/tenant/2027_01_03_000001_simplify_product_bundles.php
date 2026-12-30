<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A bundle makes its own item, and takes its price and barcode on its form (spec §6.2). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_bundles', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->change(); // empty until its item is made, in the same save
            $table->boolean('owns_item')->default(false); // Zanix made the item: it goes when the bundle is deleted
            // Only what the form sends: the item keeps them (ProductBundleController::liveValues), these stay empty.
            $table->decimal('price', 21, 3)->nullable();
            $table->decimal('separate_price', 21, 3)->nullable();
            $table->string('barcode', 140)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_bundles', fn (Blueprint $table) => $table->dropColumn(['owns_item', 'price', 'separate_price', 'barcode']));
    }
};

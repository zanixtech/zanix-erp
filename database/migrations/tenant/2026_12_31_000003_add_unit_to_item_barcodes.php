<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A barcode can be for one of the item's other units (a set, a carton); empty, it is for the stock unit. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_barcodes', fn (Blueprint $table) => $table->foreignId('uom_id')->nullable()->index()->constrained('uoms'));
    }

    public function down(): void
    {
        Schema::table('item_barcodes', fn (Blueprint $table) => $table->dropConstrainedForeignId('uom_id'));
    }
};

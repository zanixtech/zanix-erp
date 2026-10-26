<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a translated value came from: "chart" for the names a chart of
 * accounts template ships (English and Kurdish for the Iraqi chart), which
 * Zanix may correct in a later release; empty for values people typed,
 * which are never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_translations', function (Blueprint $table) {
            $table->string('source', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('data_translations', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The amount a document prints "in words" (spec §4.6), e.g. grand_total. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doc_types', fn (Blueprint $table) => $table->string('total_field', 64)->nullable()->after('date_field'));
    }

    public function down(): void
    {
        Schema::table('doc_types', fn (Blueprint $table) => $table->dropColumn('total_field'));
    }
};

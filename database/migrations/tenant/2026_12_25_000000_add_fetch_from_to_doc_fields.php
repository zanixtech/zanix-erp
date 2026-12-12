<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A field filled from the record another of its links points at, as ERPNext's
 * "fetch from": "customer_id.territory_id" fills it with the chosen customer's territory.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doc_fields', fn (Blueprint $table) => $table->string('fetch_from')->nullable()->after('link_filters'));
    }

    public function down(): void
    {
        Schema::table('doc_fields', fn (Blueprint $table) => $table->dropColumn('fetch_from'));
    }
};

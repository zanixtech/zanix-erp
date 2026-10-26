<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which records a link field offers, e.g. only non-group accounts of the
 * document's company: {"is_group": false, "company_id": "$company_id"}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doc_fields', fn (Blueprint $table) => $table->jsonb('link_filters')->nullable()->after('options'));
    }

    public function down(): void
    {
        Schema::table('doc_fields', fn (Blueprint $table) => $table->dropColumn('link_filters'));
    }
};

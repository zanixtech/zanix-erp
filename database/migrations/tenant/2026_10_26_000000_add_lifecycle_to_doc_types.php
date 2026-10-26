<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Child tables (rows of a document, e.g. invoice lines) and the document
 * lifecycle Draft → Submitted → Cancelled → Amended (spec §4.12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doc_types', function (Blueprint $table) {
            $table->boolean('is_child')->default(false)->after('module');       // rows inside another document
            $table->boolean('is_submittable')->default(false)->after('is_child');
            $table->string('controller')->nullable()->after('is_submittable');  // class with the doc type's business rules
        });
    }

    public function down(): void
    {
        Schema::table('doc_types', fn (Blueprint $table) => $table->dropColumn(['is_child', 'is_submittable', 'controller']));
    }
};

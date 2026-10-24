<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Translatable data (spec §4.3): a field marked translatable keeps its main
 * value in the document and a value per language here, e.g. an item's
 * Arabic name for Arabic invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doc_fields', function (Blueprint $table) {
            $table->boolean('is_translatable')->default(false);
        });

        Schema::create('data_translations', function (Blueprint $table) {
            $table->id();
            $table->string('doc_type', 64);
            $table->unsignedBigInteger('doc_id');
            $table->string('fieldname', 64);
            $table->string('locale', 10);
            $table->text('value');
            $table->timestamps();
            $table->unique(['doc_type', 'doc_id', 'fieldname', 'locale']);
            $table->index(['doc_type', 'fieldname', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_translations');
        Schema::table('doc_fields', fn (Blueprint $table) => $table->dropColumn('is_translatable'));
    }
};

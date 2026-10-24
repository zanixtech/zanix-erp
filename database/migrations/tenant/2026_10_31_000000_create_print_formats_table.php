<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print formats (spec §4.6): a customer's own templates per doc type. The
 * standard format is generated from metadata and needs no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_formats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_type_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('template');                       // sandboxed Twig (HTML)
            $table->text('css')->nullable();
            $table->string('paper', 10)->default('A4');     // A4 | A5 | Letter | 80mm
            $table->string('orientation', 1)->default('P'); // P | L
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['doc_type_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_formats');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Learning Hub (spec §9.2): the English pages live in the code (docs/learning-hub/en);
 * the team's Kurdish and Arabic versions and each page's video live here, with the
 * hash of the English they were made from, so an out-of-date translation shows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_hub_translations', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100);
            $table->string('locale', 10);
            $table->string('title', 200)->nullable();
            $table->longText('body')->nullable();
            $table->string('source_hash', 32)->nullable();
            $table->string('video_url', 500)->nullable();
            $table->string('updated_by', 140)->nullable();
            $table->timestamps();
            $table->unique(['slug', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_hub_translations');
    }
};

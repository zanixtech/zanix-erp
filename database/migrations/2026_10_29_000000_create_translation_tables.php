<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Languages and UI translations as data (spec §4.3), shared by every
 * tenant. Kurdish and Arabic are written by people in the owner portal's
 * translation editor; nothing is machine-translated (spec §2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('languages', function (Blueprint $table) {
            $table->string('code', 10)->primary();      // Laravel locale, e.g. en, ckb, ar
            $table->string('name', 60);                 // English name
            $table->string('native_name', 60);          // name in the language itself
            $table->string('direction', 3);             // ltr | rtl
            $table->boolean('is_enabled')->default(true)->index();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('languages')->insert([
            ['code' => 'en', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'ckb', 'name' => 'Kurdish (Sorani)', 'native_name' => 'کوردی (سۆرانی)', 'direction' => 'rtl', 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'ar', 'name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'sort' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Every English string the product shows. namespace '' + group '*' are Zanix's own
        // sentences (the key is the English text); others are Laravel/Filament groups.
        Schema::create('translation_keys', function (Blueprint $table) {
            $table->id();
            $table->string('namespace', 60)->default('');
            $table->string('group', 120);
            $table->text('key');
            $table->char('key_hash', 32);
            $table->text('source');                     // the English text
            $table->char('source_hash', 32);
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['namespace', 'group', 'key_hash']);
            $table->index(['namespace', 'group']);
        });

        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('translation_key_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 10);
            $table->text('value');
            $table->char('source_hash', 32);            // English it was translated from; differs = out of date
            $table->string('origin', 10);               // file (shipped with Laravel/Filament) | manual (editor)
            $table->foreignId('updated_by')->nullable()->constrained('owner_users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['translation_key_id', 'locale']);
            $table->index('locale');
            $table->foreign('locale')->references('code')->on('languages')->cascadeOnDelete();
        });

        // Bumped on every change, so cached translations are refreshed everywhere.
        Schema::create('translation_versions', function (Blueprint $table) {
            $table->string('locale', 10)->primary();
            $table->unsignedBigInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_versions');
        Schema::dropIfExists('translations');
        Schema::dropIfExists('translation_keys');
        Schema::dropIfExists('languages');
    }
};

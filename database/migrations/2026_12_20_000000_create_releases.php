<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Releases (spec §4.8, §8.5): each deploy registers its version and the folder
 * its code lives in. Tenants see a release once the team publishes it, as
 * mandatory (with a deadline) or optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 60)->unique();
            $table->string('directory', 120)->nullable();
            $table->string('github_url', 300)->nullable();
            $table->longText('notes')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('published_by', 140)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('releases');
    }
};

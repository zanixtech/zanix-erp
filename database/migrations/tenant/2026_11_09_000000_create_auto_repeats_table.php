<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Recurring documents (spec §4.13), e.g. monthly rent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_repeats', function (Blueprint $table) {
            $table->id();
            $table->string('title', 140)->nullable()->index();
            $table->string('reference_doctype', 64)->index();
            $table->string('reference_name', 140)->index();
            $table->string('frequency', 20)->index();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_date')->nullable()->index();
            $table->boolean('submit_on_create')->default(false);
            $table->boolean('is_enabled')->default(true)->index();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('last_created', 140)->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_repeats');
    }
};

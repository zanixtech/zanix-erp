<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zanix staff who sign in to the owner portal (landlord database).
 * Tenant users live in each tenant's own database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('role', 20)->index(); // owner | support | finance (spec §8.7)
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('owner_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_password_reset_tokens');
        Schema::dropIfExists('owner_users');
    }
};

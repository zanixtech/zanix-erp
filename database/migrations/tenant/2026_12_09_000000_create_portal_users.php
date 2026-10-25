<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer portal (spec §6.3): a customer's own people sign in to see their
 * invoices. Kept apart from staff users: own table, own guard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->index()->constrained('customers');
            $table->string('name', 140);
            $table->string('email', 190)->unique();
            $table->string('password')->nullable();
            $table->string('locale', 10)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->string('invite_token', 64)->nullable()->unique();
            $table->timestamp('invite_expires_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_users');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes users send to the Zanix Telegram bot to link their account
 * (spec §4.7). Central, because one bot serves every tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_link_codes', function (Blueprint $table) {
            $table->string('code', 16)->primary();
            $table->string('tenant_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('expires_at')->index();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_link_codes');
    }
};

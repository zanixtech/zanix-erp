<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('status', 20)->index(); // see App\Enums\TenantStatus
            $table->string('app_version', 20)->index(); // version the tenant runs (spec §4.8)
            $table->timestamp('trial_ends_at')->nullable()->index();
            $table->timestamps();
            $table->jsonb('data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};

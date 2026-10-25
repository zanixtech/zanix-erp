<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's life (spec §8.1–8.3): paid until, read-only and why, suspended
 * and why, cancelled and when the data goes; backups kept after deletion
 * (90 days).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->date('paid_until')->nullable();
            $table->string('status_reason', 255)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->date('delete_after')->nullable();
        });

        Schema::create('tenant_backups', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index(); // no foreign key: the customer may be deleted
            $table->string('tenant_name', 140);
            $table->string('subdomain', 63)->nullable();
            $table->string('path', 255);
            $table->unsignedBigInteger('size')->default(0);
            $table->string('reason', 20);
            $table->date('delete_after')->nullable()->index();
            $table->string('made_by', 140)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_backups');
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['paid_until', 'status_reason', 'cancelled_at', 'delete_after']));
    }
};

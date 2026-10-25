<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription payments (spec §8.4): cash recorded by the Zanix team at
 * launch; card and wallet gateways later, each through the same table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->string('tenant_name', 140);
            $table->decimal('amount', 10, 2);
            $table->string('gateway', 30)->default('cash')->index();
            $table->string('reference', 140)->nullable();
            $table->unsignedSmallInteger('months');
            $table->date('covers_from');
            $table->date('covers_until');
            $table->date('received_on')->index();
            $table->string('note', 500)->nullable();
            $table->string('recorded_by', 140)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('voided_by', 140)->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};

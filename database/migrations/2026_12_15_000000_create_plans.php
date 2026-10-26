<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plans (spec §8.1): created and priced from the owner portal, monthly and
 * yearly in USD, each with limits on users, companies, storage and modules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('description', 500)->nullable();
            $table->decimal('monthly_price', 10, 2)->default(0);
            $table->decimal('yearly_price', 10, 2)->default(0);
            $table->unsignedInteger('max_users')->nullable();
            $table->unsignedInteger('max_companies')->nullable();
            $table->unsignedInteger('storage_mb')->default(1024);
            $table->jsonb('modules');
            $table->boolean('is_public')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->index()->constrained('plans');
            $table->string('billing_cycle', 10)->default('monthly');
            $table->foreignId('pending_plan_id')->nullable()->constrained('plans'); // a downgrade waiting for the customer to choose who keeps access
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropConstrainedForeignId('pending_plan_id');
            $table->dropColumn('billing_cycle');
        });
        Schema::dropIfExists('plans');
    }
};

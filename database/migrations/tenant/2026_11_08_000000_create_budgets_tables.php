<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Budgets per cost centre and fiscal year (spec §6.1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('fiscal_year_id')->index()->constrained();
            $table->foreignId('cost_center_id')->index()->constrained();
            $table->string('action_if_exceeded', 20)->default('Stop')->index();
            $table->decimal('total_budget', 21, 3)->default(0);
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('budget_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->decimal('budget_amount', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_accounts');
        Schema::dropIfExists('budgets');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed assets with automatic depreciation (spec §6.1): categories hold the
 * accounts and usual life, each asset gets a schedule, and every due line is
 * posted as a depreciation journal entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->id();
            $table->string('category_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('fixed_asset_account_id')->index()->constrained('accounts');
            $table->foreignId('accumulated_depreciation_account_id')->index()->constrained('accounts');
            $table->foreignId('depreciation_expense_account_id')->index()->constrained('accounts');
            $table->string('depreciation_method', 40)->default('Straight Line');
            $table->unsignedInteger('useful_life_months')->nullable();
            $table->unsignedSmallInteger('frequency_months')->default(1);
            $table->decimal('depreciation_rate', 21, 9)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'category_name']);
        });

        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->string('asset_name', 140)->index();
            $table->foreignId('asset_category_id')->index()->constrained('asset_categories');
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('branch_id')->nullable()->index()->constrained('branches');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->string('location', 140)->nullable();
            $table->string('custodian', 140)->nullable();
            $table->string('serial_no', 140)->nullable()->index();
            $table->string('purchase_invoice', 140)->nullable()->index();
            $table->date('purchase_date');
            $table->date('available_for_use_date')->index();
            $table->decimal('gross_amount', 21, 3)->default(0);
            $table->decimal('salvage_value', 21, 3)->default(0);
            $table->decimal('opening_accumulated_depreciation', 21, 3)->default(0);
            $table->string('depreciation_method', 40)->nullable();
            $table->unsignedInteger('useful_life_months')->nullable();
            $table->unsignedSmallInteger('frequency_months')->nullable();
            $table->decimal('depreciation_rate', 21, 9)->nullable();
            $table->decimal('accumulated_depreciation', 21, 3)->default(0);
            $table->decimal('value_after_depreciation', 21, 3)->default(0);
            $table->date('disposal_date')->nullable();
            $table->string('status', 30)->nullable()->index();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('asset_depreciation_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->date('schedule_date')->index();
            $table->decimal('amount', 21, 3);
            $table->decimal('accumulated', 21, 3);
            $table->unsignedBigInteger('journal_entry_id')->nullable()->index();
            $table->string('journal_entry', 140)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_depreciation_schedules');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('asset_categories');
    }
};

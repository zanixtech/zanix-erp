<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point of sale (spec §6.4): POS profiles (where and how a till sells) and
 * cashier shifts, opened and closed with a cash count per payment method.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('profile_name', 140)->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('warehouse_id')->index()->constrained('warehouses');
            $table->foreignId('price_list_id')->nullable()->index()->constrained('price_lists');
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->foreignId('cash_method_id')->nullable()->index()->constrained('payment_methods');
            $table->foreignId('branch_id')->nullable()->index()->constrained('branches');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'profile_name']);
        });

        Schema::create('pos_profile_methods', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('payment_method_id')->index()->constrained('payment_methods');
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::create('pos_shifts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('pos_profile_id')->index()->constrained('pos_profiles');
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('cashier_id')->nullable()->index()->constrained('users');
            $table->string('cashier', 140)->nullable()->index();
            $table->date('posting_date')->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('invoice_count')->default(0);
            $table->decimal('total_sales', 21, 3)->default(0);
            $table->decimal('total_difference', 21, 3)->default(0);
            $table->string('status', 20)->nullable()->index();
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('pos_shift_counts', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('payment_method_id')->index()->constrained('payment_methods');
            $table->decimal('opening_amount', 21, 3)->nullable();
            $table->decimal('expected_amount', 21, 3)->nullable();
            $table->decimal('counted_amount', 21, 3)->nullable();
            $table->decimal('difference', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        foreach (['sales_invoices', 'payment_entries', 'sales_returns'] as $documents) {
            Schema::table($documents, fn (Blueprint $table) => $table->foreignId('pos_shift_id')->nullable()->index()->constrained('pos_shifts'));
        }
    }

    public function down(): void
    {
        foreach (['sales_invoices', 'payment_entries', 'sales_returns'] as $documents) {
            Schema::table($documents, fn (Blueprint $table) => $table->dropConstrainedForeignId('pos_shift_id'));
        }
        foreach (['pos_shift_counts', 'pos_shifts', 'pos_profile_methods', 'pos_profiles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

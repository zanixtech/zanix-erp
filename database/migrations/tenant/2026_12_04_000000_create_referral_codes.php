<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Referral codes (spec §6.3): a code from a person, partner or campaign given
 * at sale time, with a discount on the whole invoice and an optional reward
 * for the code's owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->string('source_type', 20)->index();
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->string('source_name', 140)->nullable()->index();
            $table->string('discount_type', 20)->default('Percentage');
            $table->decimal('discount_value', 21, 9)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_upto')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->string('reward_type', 30)->default('None');
            $table->foreignId('reward_item_id')->nullable()->index()->constrained('items');
            $table->decimal('reward_qty', 21, 6)->nullable();
            $table->decimal('reward_amount', 21, 3)->nullable();
            $table->decimal('reward_percent', 21, 9)->nullable();
            $table->foreignId('expense_account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('payable_account_id')->nullable()->index()->constrained('accounts');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->string('referral_code', 140)->nullable();
            $table->foreignId('referral_code_id')->nullable()->index()->constrained('referral_codes');
            $table->decimal('referral_discount', 21, 3)->default(0);
        });

        Schema::create('referral_rewards', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('referral_code_id')->index()->constrained('referral_codes');
            $table->foreignId('sales_invoice_id')->index()->constrained('sales_invoices');
            $table->string('sales_invoice', 140)->index();
            $table->date('posting_date')->index();
            $table->string('reward_type', 30);
            $table->decimal('amount', 21, 3)->nullable();
            $table->foreignId('item_id')->nullable()->index()->constrained('items');
            $table->decimal('qty', 21, 6)->nullable();
            $table->string('status', 20)->index();
            $table->date('settled_date')->nullable();
            $table->string('stock_entry', 140)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_rewards');
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referral_code_id');
            $table->dropColumn(['referral_code', 'referral_discount']);
        });
        Schema::dropIfExists('referral_codes');
    }
};

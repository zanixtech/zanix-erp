<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing rules and promotions (spec §6.3, like ERPNext): discounts, fixed
 * prices and free items per item, brand, item group or everything, for a
 * period, a customer or a customer group.
 */
return new class extends Migration
{
    private const LINES = ['quotation_items', 'sales_order_items', 'delivery_note_items', 'sales_invoice_items', 'purchase_order_items', 'purchase_receipt_items', 'purchase_invoice_items', 'sales_return_items', 'purchase_return_items'];

    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('brand_name', 140)->unique();
            $table->timestamps();
        });
        Schema::table('items', fn (Blueprint $table) => $table->foreignId('brand_id')->nullable()->index()->constrained('brands'));

        Schema::create('pricing_rules', function (Blueprint $table) {
            $table->id();
            $table->string('title', 140)->index();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->string('applies_to', 20)->default('Selling')->index();
            $table->string('apply_on', 20)->default('Item')->index();
            $table->foreignId('item_id')->nullable()->index()->constrained('items');
            $table->foreignId('item_group_id')->nullable()->index()->constrained('item_groups');
            $table->foreignId('brand_id')->nullable()->index()->constrained('brands');
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->foreignId('customer_group_id')->nullable()->index()->constrained('customer_groups');
            $table->foreignId('supplier_id')->nullable()->index()->constrained('suppliers');
            $table->date('valid_from')->nullable()->index();
            $table->date('valid_upto')->nullable()->index();
            $table->decimal('min_qty', 21, 6)->nullable();
            $table->string('rule_type', 20)->default('Discount %');
            $table->decimal('discount_percentage', 21, 9)->nullable();
            $table->decimal('discount_amount', 21, 3)->nullable();
            $table->decimal('fixed_rate', 21, 3)->nullable();
            $table->foreignId('free_item_id')->nullable()->index()->constrained('items');
            $table->decimal('free_qty', 21, 6)->nullable();
            $table->boolean('repeat_free')->default(true);
            $table->integer('priority')->default(0);
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        foreach (self::LINES as $lines) {
            Schema::table($lines, function (Blueprint $table) {
                $table->boolean('is_free_item')->default(false);
                $table->foreignId('pricing_rule_id')->nullable()->index()->constrained('pricing_rules');
                $table->decimal('rule_discount', 21, 9)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::LINES as $lines) {
            Schema::table($lines, function (Blueprint $table) {
                $table->dropConstrainedForeignId('pricing_rule_id');
                $table->dropColumn(['is_free_item', 'rule_discount']);
            });
        }
        Schema::dropIfExists('pricing_rules');
        Schema::table('items', fn (Blueprint $table) => $table->dropConstrainedForeignId('brand_id'));
        Schema::dropIfExists('brands');
    }
};

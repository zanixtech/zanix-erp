<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts per customer and per territory, as in ERPNext (spec §6.3):
 * a customer's own receivable account per company (ERPNext's Party Account);
 * a territory's receivable, sales, cost-of-goods and discount accounts,
 * warehouse, cash payment method and usual discount (NLD's "Territories Account"). Invoices keep
 * the receivable account they were posted to ("Debit To"), take an invoice
 * discount (% or amount) that can be booked to a discount account, and each
 * line keeps its cost-of-goods account and its share of the discount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $this->child($table);
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('receivable_account_id')->nullable()->index()->constrained('accounts');
        });

        Schema::create('territory_accounts', function (Blueprint $table) {
            $this->child($table);
            $table->foreignId('company_id')->index()->constrained();
            foreach (['receivable_account_id', 'income_account_id', 'cogs_account_id', 'discount_account_id'] as $account) {
                $table->foreignId($account)->nullable()->index()->constrained('accounts');
            }
            $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('payment_method_id')->nullable()->index()->constrained('payment_methods');
            $table->decimal('discount_percentage', 21, 9)->nullable();
            $table->decimal('discount_amount', 21, 3)->nullable();
        });

        foreach (['quotations', 'sales_orders', 'delivery_notes', 'sales_invoices'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('additional_discount_percentage', 21, 9)->nullable();
                $table->decimal('discount_amount', 21, 3)->nullable();
            });
        }
        foreach (['sales_invoices', 'sales_returns'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('receivable_account_id')->nullable()->index()->constrained('accounts');
                $table->foreignId('discount_account_id')->nullable()->index()->constrained('accounts');
            });
        }
        foreach (['sales_invoice_items', 'sales_return_items', 'delivery_note_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('expense_account_id')->nullable()->index()->constrained('accounts'));
        }
        foreach (['sales_invoice_items', 'sales_return_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('distributed_discount_amount', 21, 3)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['sales_invoice_items', 'sales_return_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('distributed_discount_amount'));
        }
        foreach (['sales_invoice_items', 'sales_return_items', 'delivery_note_items'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('expense_account_id'));
        }
        foreach (['sales_invoices', 'sales_returns'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('receivable_account_id');
                $table->dropConstrainedForeignId('discount_account_id');
            });
        }
        foreach (['quotations', 'sales_orders', 'delivery_notes', 'sales_invoices'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['additional_discount_percentage', 'discount_amount']));
        }
        Schema::dropIfExists('territory_accounts');
        Schema::dropIfExists('customer_accounts');
    }

    private function child(Blueprint $table): void
    {
        $table->id();
        $table->string('parent_type', 64);
        $table->unsignedBigInteger('parent_id');
        $table->string('parent_field', 64);
        $table->unsignedInteger('idx');
        $table->timestamps();
        $table->index(['parent_type', 'parent_id']);
    }
};

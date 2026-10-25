<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales and purchase invoices with payment terms (spec §6.1, §6.3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_terms_templates', function (Blueprint $table) {
            $table->id();
            $table->string('template_name', 140)->unique();
            $table->timestamps();
        });

        Schema::create('payment_terms', function (Blueprint $table) {
            $table->id();
            $this->child($table);
            $table->decimal('invoice_portion', 21, 9);
            $table->unsignedInteger('credit_days')->default(0);
            $table->string('description', 140)->nullable();
            $table->timestamps();
        });

        foreach (['customers', 'suppliers'] as $parties) {
            Schema::table($parties, fn (Blueprint $table) => $table->foreignId('payment_terms_template_id')->nullable()->index()->constrained('payment_terms_templates'));
        }

        // Per company: an item's warehouse and accounts.
        Schema::create('item_defaults', function (Blueprint $table) {
            $table->id();
            $this->child($table);
            $table->foreignId('company_id')->index()->constrained();
            $table->foreignId('default_warehouse_id')->nullable()->index()->constrained('warehouses');
            $table->foreignId('income_account_id')->nullable()->index()->constrained('accounts');
            $table->foreignId('expense_account_id')->nullable()->index()->constrained('accounts');
            $table->timestamps();
        });

        foreach (['sales_invoices' => 'customer_id', 'purchase_invoices' => 'supplier_id'] as $invoices => $party) {
            Schema::create($invoices, function (Blueprint $table) use ($invoices, $party) {
                $table->id();
                $table->string('name', 140)->unique();
                $table->foreignId('company_id')->index()->constrained();
                $table->foreignId($party)->index()->constrained($party === 'customer_id' ? 'customers' : 'suppliers');
                $table->date('posting_date')->index();
                $table->date('due_date')->nullable()->index();
                if ($invoices === 'purchase_invoices') {
                    $table->string('bill_no', 140)->nullable()->index();
                    $table->date('bill_date')->nullable();
                }
                $table->foreignId('currency_id')->index()->constrained('currencies');
                $table->decimal('conversion_rate', 21, 9)->default(1);
                $table->foreignId('price_list_id')->nullable()->index()->constrained('price_lists');
                $table->foreignId('tax_template_id')->nullable()->index()->constrained('tax_templates');
                $table->foreignId('payment_terms_template_id')->nullable()->index()->constrained('payment_terms_templates');
                $table->boolean('update_stock')->default(true);
                $table->foreignId('set_warehouse_id')->nullable()->index()->constrained('warehouses');
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                $table->decimal('total_qty', 21, 6)->default(0);
                $table->decimal('total', 21, 3)->default(0);
                $table->decimal('net_total', 21, 3)->default(0);
                $table->decimal('total_taxes', 21, 3)->default(0);
                $table->decimal('withholding_amount', 21, 3)->default(0);
                $table->decimal('grand_total', 21, 3)->default(0);
                $table->decimal('base_grand_total', 21, 3)->default(0);
                $table->decimal('outstanding_amount', 21, 3)->default(0);
                $table->string('status', 20)->default('Draft')->index();
                $table->text('remarks')->nullable();
                $table->unsignedSmallInteger('docstatus')->default(0)->index();
                $table->foreignId('amended_from')->nullable()->index();
                $table->timestamps();
            });
        }

        foreach (['sales_invoice_items' => 'income_account_id', 'purchase_invoice_items' => 'expense_account_id'] as $rows => $account) {
            Schema::create($rows, function (Blueprint $table) use ($account) {
                $table->id();
                $this->child($table);
                $table->foreignId('item_id')->index()->constrained('items');
                $table->string('item_name', 140)->nullable();
                $table->decimal('qty', 21, 6)->nullable();
                $table->foreignId('uom_id')->nullable()->index()->constrained('uoms');
                $table->decimal('conversion_factor', 21, 9)->nullable();
                $table->decimal('stock_qty', 21, 6)->nullable();
                $table->decimal('price_list_rate', 21, 3)->nullable();
                $table->decimal('discount_percentage', 21, 9)->nullable();
                $table->decimal('rate', 21, 3)->nullable();
                $table->decimal('amount', 21, 3)->nullable();
                $table->decimal('net_amount', 21, 3)->nullable();
                $table->foreignId($account)->nullable()->index()->constrained('accounts');
                $table->foreignId('warehouse_id')->nullable()->index()->constrained('warehouses');
                $table->foreignId('batch_id')->nullable()->index()->constrained('batches');
                $table->text('serial_nos')->nullable();
                $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
                $table->timestamps();
            });
        }

        Schema::create('invoice_taxes', function (Blueprint $table) {
            $table->id();
            $this->child($table);
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->decimal('rate', 21, 9);
            $table->string('description', 140)->nullable();
            $table->boolean('included_in_price')->default(false);
            $table->decimal('tax_amount', 21, 3)->nullable();
            $table->timestamps();
        });

        Schema::create('payment_schedules', function (Blueprint $table) {
            $table->id();
            $this->child($table);
            $table->date('due_date');
            $table->decimal('invoice_portion', 21, 9);
            $table->decimal('payment_amount', 21, 3);
            $table->decimal('outstanding', 21, 3);
            $table->timestamps();
        });
    }

    private function child(Blueprint $table): void
    {
        $table->string('parent_type', 64);
        $table->unsignedBigInteger('parent_id');
        $table->string('parent_field', 64);
        $table->unsignedInteger('idx');
        $table->index(['parent_type', 'parent_id']);
    }

    public function down(): void
    {
        foreach (['payment_schedules', 'invoice_taxes', 'purchase_invoice_items', 'sales_invoice_items', 'purchase_invoices', 'sales_invoices', 'item_defaults'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['customers', 'suppliers'] as $parties) {
            Schema::table($parties, fn (Blueprint $table) => $table->dropConstrainedForeignId('payment_terms_template_id'));
        }
        Schema::dropIfExists('payment_terms');
        Schema::dropIfExists('payment_terms_templates');
    }
};

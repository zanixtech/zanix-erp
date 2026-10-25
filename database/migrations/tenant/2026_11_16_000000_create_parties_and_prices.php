<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customers and suppliers, price lists and item prices (spec §6.3), and the
 * party on ledger lines, so receivables and payables can be followed per
 * customer and supplier.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['customer_groups' => 'customer_group_name', 'supplier_groups' => 'supplier_group_name'] as $table => $name) {
            Schema::create($table, function (Blueprint $t) use ($table, $name) {
                $t->id();
                $t->string($name, 140)->unique();
                $t->foreignId('parent_'.substr($table, 0, -1).'_id')->nullable()->index()->constrained($table);
                $t->boolean('is_group')->default(false)->index();
                $t->timestamps();
            });
        }

        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->string('price_list_name', 140)->unique();
            $table->foreignId('currency_id')->index()->constrained('currencies');
            $table->boolean('selling')->default(true)->index();
            $table->boolean('buying')->default(false)->index();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('item_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->index()->constrained('items');
            $table->foreignId('price_list_id')->index()->constrained('price_lists');
            $table->foreignId('uom_id')->nullable()->index()->constrained('uoms');
            $table->decimal('price_list_rate', 21, 3);
            $table->date('valid_from')->nullable()->index();
            $table->timestamps();
        });

        foreach (['customers' => ['customer_name', 'customer_group_id', 'customer_groups'], 'suppliers' => ['supplier_name', 'supplier_group_id', 'supplier_groups']] as $table => [$name, $group, $groups]) {
            Schema::create($table, function (Blueprint $t) use ($name, $group, $groups) {
                $t->id();
                $t->string('name', 140)->unique(); // the customer or supplier code
                $t->string($name, 140)->index();
                $t->foreignId($group)->index()->constrained($groups);
                $t->string('party_type', 20)->default('Company')->index();
                $t->string('tax_id', 40)->nullable()->index();
                $t->string('phone', 40)->nullable()->index();
                $t->string('email', 140)->nullable();
                $t->text('address')->nullable();
                $t->foreignId('default_price_list_id')->nullable()->index()->constrained('price_lists');
                $t->foreignId('default_currency_id')->nullable()->index()->constrained('currencies');
                $t->boolean('is_enabled')->default(true)->index();
                $t->timestamps();
            });
        }

        Schema::create('customer_credit_limits', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('company_id')->index()->constrained();
            $table->decimal('credit_limit', 21, 3)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::table('gl_entries', function (Blueprint $table) {
            $table->string('party_type', 20)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->index(['party_type', 'party_id', 'company_id']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('default_receivable_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('default_payable_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
            $table->foreignId('default_income_account_id')->nullable()->index()->constrained('accounts')->nullOnDelete();
        });

        $roles = ['standard' => ['1130', '2110', '4100'], 'iraqi_unified' => ['13214', '23214', '4211']];
        foreach (DB::table('companies')->whereNotNull('chart_template')->get(['id', 'chart_template']) as $company) {
            [$receivable, $payable, $income] = $roles[$company->chart_template] ?? [null, null, null];
            $find = fn (?string $n) => $n ? DB::table('accounts')->where(['company_id' => $company->id, 'account_number' => $n])->value('id') : null;
            DB::table('companies')->where('id', $company->id)->update([
                'default_receivable_account_id' => $find($receivable), 'default_payable_account_id' => $find($payable), 'default_income_account_id' => $find($income),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_income_account_id');
            $table->dropConstrainedForeignId('default_payable_account_id');
            $table->dropConstrainedForeignId('default_receivable_account_id');
        });
        Schema::table('gl_entries', function (Blueprint $table) {
            $table->dropIndex(['party_type', 'party_id', 'company_id']);
            $table->dropColumn(['party_type', 'party_id']);
        });
        foreach (['customer_credit_limits', 'suppliers', 'customers', 'item_prices', 'price_lists', 'supplier_groups', 'customer_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

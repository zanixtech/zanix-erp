<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting core (spec §6.1): fiscal years, chart of accounts, cost
 * centres, daily exchange rates, payment methods, the general ledger and
 * journal entries. Amounts are numeric(21,3): exact, never rounded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('year_name', 40)->index();
            $table->date('year_start_date')->index();
            $table->date('year_end_date')->index();
            $table->boolean('is_closed')->default(false);
            $table->timestamps();
            $table->unique(['company_id', 'year_name']);
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('account_number', 30)->nullable()->index();
            $table->string('account_name', 140)->index();
            $table->foreignId('parent_account_id')->nullable()->index()->constrained('accounts');
            $table->string('root_type', 20)->index();      // Asset, Liability, Equity, Income, Expense
            $table->string('account_type', 40)->nullable()->index();
            $table->boolean('is_group')->default(false)->index();
            $table->foreignId('account_currency_id')->nullable()->index()->constrained('currencies');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });
        DB::statement('create unique index accounts_company_number_unique on accounts (company_id, account_number) where account_number is not null');
        DB::statement('create unique index accounts_company_name_parent_unique on accounts (company_id, parent_account_id, account_name)');

        Schema::create('cost_centers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('cost_center_name', 140)->index();
            $table->foreignId('parent_cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->boolean('is_group')->default(false);
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'cost_center_name']);
        });

        Schema::create('currency_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->date('rate_date')->index();
            $table->foreignId('from_currency_id')->index()->constrained('currencies');
            $table->foreignId('to_currency_id')->index()->constrained('currencies');
            $table->decimal('exchange_rate', 21, 9);
            $table->timestamps();
            $table->unique(['company_id', 'rate_date', 'from_currency_id', 'to_currency_id']);
            $table->index(['company_id', 'from_currency_id', 'to_currency_id', 'rate_date']);
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->index()->constrained();
            $table->string('method_name', 140)->index();
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
            $table->unique(['company_id', 'method_name']);
        });

        Schema::create('gl_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->date('posting_date');
            $table->foreignId('fiscal_year_id')->constrained();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('cost_center_id')->nullable()->constrained();
            $table->decimal('debit', 21, 3)->default(0);                       // company currency
            $table->decimal('credit', 21, 3)->default(0);
            $table->foreignId('account_currency_id')->constrained('currencies');
            $table->decimal('debit_in_account_currency', 21, 3)->default(0);
            $table->decimal('credit_in_account_currency', 21, 3)->default(0);
            $table->decimal('exchange_rate', 21, 9)->default(1);
            $table->string('voucher_type', 64);                                   // doc type name
            $table->unsignedBigInteger('voucher_id');
            $table->string('voucher_no', 140);
            $table->unsignedBigInteger('voucher_detail_id')->nullable();         // the line it came from
            $table->text('remarks')->nullable();
            $table->boolean('is_cancelled')->default(false);                      // original and reversal both marked
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['company_id', 'account_id', 'posting_date']);
            $table->index(['company_id', 'posting_date']);
            $table->index(['voucher_type', 'voucher_id']);
            $table->index('cost_center_id');
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained();
            $table->date('posting_date')->index();
            $table->string('entry_type', 40)->index();
            $table->string('title', 140)->nullable()->index();
            $table->decimal('total_debit', 21, 3)->default(0);
            $table->decimal('total_credit', 21, 3)->default(0);
            $table->text('user_remark')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('journal_entry_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->foreignId('cost_center_id')->nullable()->index()->constrained('cost_centers');
            $table->decimal('debit_in_account_currency', 21, 3)->nullable();
            $table->decimal('credit_in_account_currency', 21, 3)->nullable();
            $table->decimal('exchange_rate', 21, 9)->nullable();
            $table->decimal('debit', 21, 3)->nullable();
            $table->decimal('credit', 21, 3)->nullable();
            $table->string('user_remark', 255)->nullable();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('default_cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropConstrainedForeignId('default_cost_center_id'));
        foreach (['journal_entry_accounts', 'journal_entries', 'gl_entries', 'payment_methods', 'currency_exchanges', 'cost_centers', 'accounts', 'fiscal_years'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

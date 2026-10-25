<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank reconciliation (spec §6.1): a bank statement's lines, each matched to
 * the entry in the books (a payment, a cleared cheque, a journal entry) that
 * moved the same money through the bank account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->foreignId('account_id')->index()->constrained('accounts');
            $table->date('from_date');
            $table->date('to_date')->index();
            $table->decimal('opening_balance', 21, 3)->default(0);
            $table->decimal('closing_balance', 21, 3)->default(0);
            $table->decimal('total_deposits', 21, 3)->default(0);
            $table->decimal('total_withdrawals', 21, 3)->default(0);
            $table->decimal('difference', 21, 3)->default(0);
            $table->unsignedInteger('unmatched')->default(0);
            $table->string('status', 20)->nullable()->index();
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->date('posting_date')->nullable();
            $table->string('description', 255)->nullable();
            $table->string('reference', 140)->nullable();
            $table->decimal('deposit', 21, 3)->nullable();
            $table->decimal('withdrawal', 21, 3)->nullable();
            $table->string('matched_voucher', 140)->nullable();
            $table->string('matched_type', 64)->nullable();
            $table->unsignedBigInteger('gl_entry_id')->nullable()->index();
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};

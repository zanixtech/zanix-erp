<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Balance Transfer (Hunar, 2026-12-24): moves what customers owe from
 * one receivable account to another (e.g. Accounts Receivable to Newroz
 * Debtors) for each customer, and keeps their invoices and returns in the new
 * account so payments and returns on them post there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_balance_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 140)->unique();
            $table->foreignId('company_id')->index()->constrained('companies');
            $table->date('posting_date')->index();
            $table->foreignId('from_account_id')->index()->constrained('accounts');
            $table->foreignId('to_account_id')->index()->constrained('accounts');
            $table->foreignId('territory_id')->nullable()->index()->constrained('territories');
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->decimal('total_amount', 21, 3)->default(0);
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('docstatus')->default(0)->index();
            $table->foreignId('amended_from')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('customer_balance_transfer_customers', function (Blueprint $table) {
            $this->child($table);
            $table->foreignId('customer_id')->index()->constrained('customers');
            $table->decimal('amount', 21, 3)->default(0);
            $table->decimal('amount_in_account_currency', 21, 3)->default(0);
        });

        Schema::create('customer_balance_transfer_documents', function (Blueprint $table) {
            $this->child($table);
            $table->string('document_type', 64);
            $table->unsignedBigInteger('document_id');
            $table->string('document_name', 140);
            $table->foreignId('customer_id')->nullable()->index()->constrained('customers');
            $table->decimal('outstanding', 21, 3)->nullable();
            $table->index(['document_type', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_balance_transfer_documents');
        Schema::dropIfExists('customer_balance_transfer_customers');
        Schema::dropIfExists('customer_balance_transfers');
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

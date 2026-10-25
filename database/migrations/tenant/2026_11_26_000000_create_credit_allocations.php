<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advances and return credit used on later invoices (spec §6.1: a payment can
 * be an advance before any invoice exists). Each row is one amount of one
 * payment or return taken off one invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_allocations', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 140);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 140);
            $table->integer('idx')->default(0);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('source_name', 140);
            $table->date('posting_date');
            $table->decimal('amount', 21, 3);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
            $table->index(['source_type', 'source_id']);
        });

        Schema::table('payment_entries', fn (Blueprint $table) => $table->decimal('advance_used', 21, 3)->default(0));
        foreach (['sales_returns', 'purchase_returns'] as $returns) {
            Schema::table($returns, fn (Blueprint $table) => $table->decimal('credit_used', 21, 3)->default(0));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_allocations');
        Schema::table('payment_entries', fn (Blueprint $table) => $table->dropColumn('advance_used'));
        foreach (['sales_returns', 'purchase_returns'] as $returns) {
            Schema::table($returns, fn (Blueprint $table) => $table->dropColumn('credit_used'));
        }
    }
};

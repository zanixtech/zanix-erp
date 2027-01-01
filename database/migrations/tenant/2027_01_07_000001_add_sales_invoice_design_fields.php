<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sales invoice's new design (Aga, 2027-01-02): goods given free on a line and the account for
 * them, when the rest will be paid (with payments planned one by one), and what a manager approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->string('pay_rest', 20)->nullable();
            $table->foreignId('free_goods_account_id')->nullable()->index()->constrained('accounts');
            $table->string('approved_for', 64)->nullable();
        });
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->decimal('free_qty', 21, 9)->nullable();
            $table->foreignId('free_uom_id')->nullable()->index()->constrained('uoms');
            $table->boolean('is_given_free')->default(false);
        });
        Schema::create('planned_payments', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 64);
            $table->unsignedBigInteger('parent_id');
            $table->string('parent_field', 64);
            $table->unsignedInteger('idx');
            $table->date('due_date');
            $table->decimal('payment_amount', 21, 3);
            $table->timestamps();
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planned_payments');
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('free_uom_id');
            $table->dropColumn(['free_qty', 'is_given_free']);
        });
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('free_goods_account_id');
            $table->dropColumn(['pay_rest', 'approved_for']);
        });
    }
};

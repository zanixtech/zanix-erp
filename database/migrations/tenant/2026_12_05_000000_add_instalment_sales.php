<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instalment sales (spec §6.3): a down payment and a monthly schedule on the
 * invoice's payment schedule, with a reminder before each due date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->decimal('down_payment', 21, 3)->nullable();
            $table->unsignedSmallInteger('instalment_count')->nullable()->index();
            $table->date('instalment_start')->nullable();
            $table->boolean('remind_customer')->default(true);
        });
        Schema::table('payment_schedules', fn (Blueprint $table) => $table->timestamp('reminded_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('payment_schedules', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->dropColumn(['down_payment', 'instalment_count', 'instalment_start', 'remind_customer']));
    }
};

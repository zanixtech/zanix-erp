<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales commission for salespeople (spec §6.3): a rate per salesperson, kept on each invoice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_persons', function (Blueprint $table) {
            $table->id();
            $table->string('person_name', 140)->unique();
            $table->decimal('commission_rate', 21, 9)->nullable();
            $table->string('phone', 40)->nullable();
            $table->boolean('is_enabled')->default(true)->index();
            $table->timestamps();
        });
        Schema::table('customers', fn (Blueprint $table) => $table->foreignId('sales_person_id')->nullable()->index()->constrained('sales_persons'));
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->foreignId('sales_person_id')->nullable()->index()->constrained('sales_persons');
            $table->decimal('commission_rate', 21, 9)->nullable();
            $table->decimal('total_commission', 21, 3)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_person_id');
            $table->dropColumn(['commission_rate', 'total_commission']);
        });
        Schema::table('customers', fn (Blueprint $table) => $table->dropConstrainedForeignId('sales_person_id'));
        Schema::dropIfExists('sales_persons');
    }
};

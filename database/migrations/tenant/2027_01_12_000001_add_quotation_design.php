<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The quotation's own design (Aga, 2027-01-02): an offer to someone who isn't a customer yet, how long it is good
 * for, what the customer answered, goods given free, a referral code, and what a manager approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->string('new_customer_name', 140)->nullable()->index();
            $table->string('new_customer_phone', 40)->nullable()->index();
            $table->string('valid_for', 20)->nullable();
            $table->string('refused_reason', 60)->nullable()->index();
            $table->foreignId('sales_person_id')->nullable()->index()->constrained('sales_persons');
            $table->string('referral_code', 140)->nullable();
            $table->foreignId('referral_code_id')->nullable()->index()->constrained('referral_codes');
            $table->decimal('referral_discount', 21, 3)->default(0);
            $table->string('approved_for', 64)->nullable();
        });
        Schema::table('quotation_items', function (Blueprint $table) {
            $table->decimal('free_qty', 21, 9)->nullable();
            $table->foreignId('free_uom_id')->nullable()->index()->constrained('uoms');
            $table->boolean('is_given_free')->default(false);
        });

        // Until now an offer's last day was always typed.
        DB::table('quotations')->whereNotNull('valid_till')->update(['valid_for' => 'On a date']);
    }

    /** customer_id stays nullable: an offer to someone new has none. */
    public function down(): void
    {
        Schema::table('quotation_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('free_uom_id');
            $table->dropColumn(['free_qty', 'is_given_free']);
        });
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_person_id');
            $table->dropConstrainedForeignId('referral_code_id');
            $table->dropColumn(['new_customer_name', 'new_customer_phone', 'valid_for', 'refused_reason', 'referral_code', 'referral_discount', 'approved_for']);
        });
    }
};

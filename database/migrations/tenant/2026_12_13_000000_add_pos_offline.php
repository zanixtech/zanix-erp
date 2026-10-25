<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS offline mode (spec §6.4): sales made while the internet was down arrive
 * later with the time they were made. A sale that took stock below zero is
 * flagged for a manager; one that can't be recorded at all is held, never lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->boolean('pos_offline')->default(false);
            $table->timestamp('pos_sold_at')->nullable();
            $table->text('pos_review')->nullable();
            $table->string('pos_reviewed_by', 140)->nullable();
            $table->timestamp('pos_reviewed_at')->nullable();
        });

        Schema::create('pos_offline_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_shift_id')->index()->constrained('pos_shifts');
            $table->uuid('client_id')->unique();
            $table->jsonb('payload');
            $table->text('error');
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by', 140)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_offline_holds');
        Schema::table('sales_invoices', fn (Blueprint $table) => $table->dropColumn(['pos_offline', 'pos_sold_at', 'pos_review', 'pos_reviewed_by', 'pos_reviewed_at']));
    }
};

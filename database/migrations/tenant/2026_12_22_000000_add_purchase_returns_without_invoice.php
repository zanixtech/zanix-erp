<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A purchase return without its invoice, as sales returns already allow (ERPNext debit notes can stand alone; spec §9.4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->boolean('without_receipt')->default(false)->index();
            $table->unsignedBigInteger('return_against_id')->nullable()->change(); // a return without its invoice has none
        });
    }

    public function down(): void
    {
        Schema::table('purchase_returns', fn (Blueprint $table) => $table->dropColumn('without_receipt'));
    }
};

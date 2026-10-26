<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Returns without a receipt (spec §6.4, decided with Aga): allowed with a manager's approval, marked as such. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->boolean('without_receipt')->default(false)->index();
            $table->unsignedBigInteger('return_against_id')->nullable()->change(); // a return without a receipt has no invoice
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', fn (Blueprint $table) => $table->dropColumn('without_receipt'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A purchase return's share of the tax withheld on its invoice: it comes back to the company, not as supplier credit. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_returns', fn (Blueprint $table) => $table->decimal('withheld_share', 21, 3)->default(0));
    }

    public function down(): void
    {
        Schema::table('purchase_returns', fn (Blueprint $table) => $table->dropColumn('withheld_share'));
    }
};

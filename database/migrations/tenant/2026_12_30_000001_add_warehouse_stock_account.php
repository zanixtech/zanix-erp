<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A warehouse can post its stock value to its own stock account (e.g. one per
 * shop), as in ERPNext; empty, it uses its parent group's, then the company's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', fn (Blueprint $table) => $table->foreignId('account_id')->nullable()->index()->constrained('accounts'));
    }

    public function down(): void
    {
        Schema::table('warehouses', fn (Blueprint $table) => $table->dropConstrainedForeignId('account_id'));
    }
};

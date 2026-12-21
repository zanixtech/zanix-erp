<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every customer needs a phone except the till's walk-in customer, which is
 * ticked "Walk-in (no phone)". The customers tills already use are ticked here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->boolean('is_walk_in')->default(false));
        DB::table('customers')->whereIn('id', DB::table('pos_profiles')->whereNotNull('customer_id')->select('customer_id'))
            ->update(['is_walk_in' => true]);
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('is_walk_in'));
    }
};

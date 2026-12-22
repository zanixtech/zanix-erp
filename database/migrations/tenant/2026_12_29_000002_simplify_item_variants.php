<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Simpler variants (Aga, 2026-12-22): an attribute can allow several values in one
 * variant (a plan's modules), and an attribute value's short code is optional, since a
 * variant's code now comes from its name. Additive: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_attributes', function (Blueprint $table) {
            $table->boolean('allows_several')->default(false);
        });
        Schema::table('item_attribute_values', function (Blueprint $table) {
            $table->string('abbreviation', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Values added without a short code get one from their name, so the column can be required again.
        DB::statement("update item_attribute_values set abbreviation = upper(left(regexp_replace(attribute_value, '[^[:alnum:]]+', '', 'g'), 20)) where abbreviation is null or abbreviation = ''");
        Schema::table('item_attribute_values', function (Blueprint $table) {
            $table->string('abbreviation', 20)->nullable(false)->change();
        });
        Schema::table('item_attributes', function (Blueprint $table) {
            $table->dropColumn('allows_several');
        });
    }
};

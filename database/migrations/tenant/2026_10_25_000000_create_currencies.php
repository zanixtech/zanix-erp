<?php

use App\Support\CurrencyCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Currencies as records (like ERPNext's Currency doc type), and Company's
 * default currency as a link to one.
 *
 * Expand step (spec §4.8): companies.default_currency (text) is kept and
 * made nullable; it is dropped in a later release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();
            $table->char('code', 3)->unique();               // ISO 4217
            $table->string('currency_name', 140)->index();
            $table->string('symbol', 10)->nullable();
            $table->unsignedSmallInteger('fraction_digits'); // decimals shown; amounts are stored to 3 (spec §6.1)
            $table->boolean('is_enabled')->default(false)->index();
            $table->timestamps();
        });

        CurrencyCatalog::install();

        Schema::table('doc_types', function (Blueprint $table) {
            $table->string('subtitle_field', 64)->nullable()->after('title_field');
            $table->string('enabled_field', 64)->nullable()->after('subtitle_field'); // only enabled records are offered in links
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('default_currency_id')->nullable()->after('abbreviation')->index()->constrained('currencies');
            $table->char('default_currency', 3)->nullable()->change();
        });

        // Existing companies: link the currency they typed, and enable it.
        DB::statement('update currencies set is_enabled = true where code in (select upper(trim(default_currency)) from companies)');
        DB::statement('update companies set default_currency_id = currencies.id from currencies where currencies.code = upper(trim(companies.default_currency))');
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropConstrainedForeignId('default_currency_id'));
        Schema::table('doc_types', fn (Blueprint $table) => $table->dropColumn(['subtitle_field', 'enabled_field']));
        Schema::dropIfExists('currencies');
    }
};

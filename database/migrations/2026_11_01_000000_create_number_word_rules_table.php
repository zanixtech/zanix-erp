<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How each language says numbers and amounts in words, for "total in words"
 * on invoices, payments and cheques (spec §4.6). Kurdish and Arabic rules are
 * written by people in the owner portal, never machine-translated; English
 * ships with Zanix.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_word_rules', function (Blueprint $table) {
            $table->string('locale', 10)->primary();
            $table->jsonb('rules');
            $table->foreignId('updated_by')->nullable()->constrained('owner_users')->nullOnDelete();
            $table->timestamps();
            $table->foreign('locale')->references('code')->on('languages')->cascadeOnDelete();
        });

        DB::table('number_word_rules')->insert([
            'locale' => 'en',
            'rules' => json_encode([
                'ones' => ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
                    'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'],
                'tens' => ['twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'],
                'hundreds' => ['one hundred', 'two hundred', 'three hundred', 'four hundred', 'five hundred',
                    'six hundred', 'seven hundred', 'eight hundred', 'nine hundred'],
                'tens_first' => true,
                'tens_joiner' => '-',
                'hundreds_joiner' => ' ',
                'scale_joiner' => ' ',
                'scales' => [
                    'thousand' => ['one' => 'one thousand', 'two' => '', 'few' => '', 'many' => 'thousand'],
                    'million' => ['one' => 'one million', 'two' => '', 'few' => '', 'many' => 'million'],
                    'billion' => ['one' => 'one billion', 'two' => '', 'few' => '', 'many' => 'billion'],
                ],
                'amount_template' => ':amount only',
                'minor_template' => ':major and :minor',
                'currencies' => [
                    'IQD' => ['major' => ['one' => 'one Iraqi dinar', 'two' => '', 'few' => '', 'many' => 'Iraqi dinars'], 'minor' => ['one' => 'one fils', 'two' => '', 'few' => '', 'many' => 'fils']],
                    'USD' => ['major' => ['one' => 'one US dollar', 'two' => '', 'few' => '', 'many' => 'US dollars'], 'minor' => ['one' => 'one cent', 'two' => '', 'few' => '', 'many' => 'cents']],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('number_word_rules');
    }
};

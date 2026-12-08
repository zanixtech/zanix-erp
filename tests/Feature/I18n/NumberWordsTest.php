<?php

namespace Tests\Feature\I18n;

use App\I18n\NumberWords;
use App\Metadata\DocTypeRegistry;
use App\Metadata\DocumentService;
use App\Metadata\MetadataSync;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\NumberWordRules;
use App\Models\OwnerUser;
use App\Models\PrintFormat;
use App\Printing\PrintRenderer;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class NumberWordsTest extends MetadataTestCase
{
    private function iqd(): Currency
    {
        return Currency::query()->where('code', 'IQD')->sole();
    }

    private function usd(): Currency
    {
        return Currency::query()->where('code', 'USD')->sole();
    }

    public function test_english_amounts_in_words(): void
    {
        $words = app(NumberWords::class);

        $this->assertSame('two million five hundred thousand Iraqi dinars only', $words->spell('2500000.000', 'en', $this->iqd()));
        $this->assertSame('one Iraqi dinar only', $words->spell('1', 'en', $this->iqd()));
        $this->assertSame('one thousand two hundred fifty US dollars and seventy-five cents only', $words->spell('1250.750', 'en', $this->usd()));
        $this->assertSame('one thousand US dollars only', $words->spell('999.995', 'en', $this->usd()), 'Rounded like the printed amount');
        $this->assertSame('nine hundred ninety-nine billion nine hundred ninety-nine million nine hundred ninety-nine thousand nine hundred ninety-nine', $words->number(999_999_999_999, NumberWordRules::query()->find('en')->rules));
    }

    public function test_languages_with_ones_before_tens_and_special_forms_for_two_and_three_to_ten(): void
    {
        // Stand-in words: the structure is what's tested; real Kurdish and Arabic are written by people.
        $rules = [
            'ones' => array_map(fn ($n) => "o{$n}", range(0, 19)),
            'tens' => array_map(fn ($n) => 't'.($n * 10), range(2, 9)),
            'hundreds' => array_map(fn ($n) => 'h'.($n * 100), range(1, 9)),
            'tens_first' => false, 'tens_joiner' => ' & ', 'hundreds_joiner' => ' & ', 'scale_joiner' => ' & ',
            'scales' => [
                'thousand' => ['one' => 'K1', 'two' => 'K2', 'few' => 'Kp', 'many' => 'K'],
                'million' => ['one' => 'M1', 'two' => 'M2', 'few' => 'Mp', 'many' => 'M'],
                'billion' => ['one' => 'B1', 'two' => '', 'few' => '', 'many' => 'B'],
            ],
            'amount_template' => 'only :amount nothing else', 'minor_template' => ':major & :minor',
            'currencies' => ['IQD' => ['major' => ['one' => 'D1', 'two' => 'D2', 'few' => 'Dp', 'many' => 'D'], 'minor' => ['one' => 'f1', 'two' => '', 'few' => '', 'many' => 'f']]],
        ];
        NumberWordRules::query()->updateOrCreate(['locale' => 'ar'], ['rules' => $rules]);
        $words = app(NumberWords::class);

        $this->assertSame('o1 & t20', $words->number(21, $rules), 'Ones before tens');
        $this->assertSame('h100 & o5', $words->number(105, $rules));
        $this->assertSame('K1', $words->number(1000, $rules), 'Exactly one');
        $this->assertSame('K2', $words->number(2000, $rules), 'Exactly two');
        $this->assertSame('o3 Kp', $words->number(3000, $rules), 'Three to ten');
        $this->assertSame('o11 K', $words->number(11000, $rules), 'Eleven and more');
        $this->assertSame('M2 & h500 K', $words->number(2_500_000, $rules));
        $this->assertSame('o2 B', $words->number(2_000_000_000, $rules), 'Empty forms fall back');
        $this->assertSame('only D2 nothing else', $words->spell('2', 'ar', $this->iqd()));
        $this->assertSame('only o15 D nothing else', $words->spell('15', 'ar', $this->iqd()));
    }

    public function test_a_language_without_rules_prints_no_words_and_a_currency_without_names_shows_its_code(): void
    {
        $this->assertNull(app(NumberWords::class)->spell('100', 'ckb', $this->iqd()));
        $this->assertSame('one hundred EUR only', app(NumberWords::class)->spell('100', 'en', Currency::query()->where('code', 'EUR')->sole()));
    }

    public function test_prints_show_the_total_in_words_in_the_print_language(): void
    {
        $orders = $this->createTestOrderDocType();
        $registry = app(DocTypeRegistry::class);
        $original = $registry->all()['test_order'];
        $registry->register('test_order', fn () => (clone $original)->totalField('amount'));
        app(MetadataSync::class)->sync();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.####']);
        $order = app(DocumentService::class)->create(DocType::named('test_order'), ['customer_name' => 'Jaff Home', 'amount' => '2500000'], $this->admin);

        $english = app(PrintRenderer::class)->html($order->fresh(), null, 'en');
        $this->assertStringContainsString('In words', $english);
        $this->assertStringContainsString('two million five hundred thousand Iraqi dinars only', $english);

        $kurdish = app(PrintRenderer::class)->html($order->fresh(), null, 'ckb');
        $this->assertStringNotContainsString('two million', $kurdish, 'No Kurdish rules yet: nothing, rather than English');

        $format = PrintFormat::query()->create(['doc_type_id' => $orders->id, 'name' => 'Cheque', 'template' => '<p>{{ words(raw.amount) }} / {{ words("12.5", "USD") }}</p>']);
        $this->assertStringContainsString('two million five hundred thousand Iraqi dinars only / twelve US dollars and fifty cents only', app(PrintRenderer::class)->html($order->fresh(), $format, 'en'));
    }

    public function test_the_zanix_team_writes_the_rules_with_a_live_preview(): void
    {
        tenancy()->end();
        $this->withoutVite();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $data = [
            'ones' => array_map(fn ($n) => "w{$n}", range(0, 19)),
            'tens' => array_map(fn ($n) => 'w'.($n * 10), range(2, 9)),
            'hundreds' => array_map(fn ($n) => 'w'.($n * 100), range(1, 9)),
            'tens_first' => false, 'tens_joiner' => ' and ',
            'amount_template' => ':amount', 'minor_template' => ':major :minor',
        ];
        $inertia = ['Accept' => 'text/html, application/xhtml+xml', 'X-Inertia' => 'true'];

        $this->json('POST', 'http://zanix.test/next/owner/number-words/preview', $data, $inertia)
            ->assertOk()->assertJsonPath('preview.3', ['number' => '21', 'words' => 'w1 and w20']);
        $this->json('PUT', 'http://zanix.test/next/owner/number-words/ar', $data, $inertia)->assertSessionHasNoErrors()->assertRedirect();

        $saved = NumberWordRules::query()->find('ar');
        $this->assertSame('w1 and w20', app(NumberWords::class)->number(21, $saved->rules));
        $this->assertSame($owner->id, $saved->updated_by);
    }
}

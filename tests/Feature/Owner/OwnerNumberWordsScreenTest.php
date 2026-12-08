<?php

namespace Tests\Feature\Owner;

use App\Enums\OwnerRole;
use App\Filament\Owner\Pages\NumberWordsEditor;
use App\I18n\NumberWords;
use App\Models\NumberWordRules;
use App\Models\OwnerUser;
use App\Notices\NoticeDisplay;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Amounts in words (spec §4.6) on React (spec §3). */
class OwnerNumberWordsScreenTest extends MetadataTestCase
{
    private const URL = 'http://zanix.test/next/owner/number-words';

    protected function setUp(): void
    {
        parent::setUp();
        tenancy()->end();
        $this->withoutVite();
    }

    public function test_the_screen_opens_a_language_with_its_words_or_empty_defaults(): void
    {
        $this->signIn(OwnerRole::Support);

        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/NumberWords')
            ->where('locale', 'ckb')->where('dir', 'rtl')
            ->where('languages.0', ['value' => 'en', 'label' => 'English'])
            ->where('languages.1.value', 'ckb')
            ->has('values.ones', 20)->has('values.tens', 8)->has('values.hundreds', 9)
            ->where('values.ones.0', '')->where('values.tens_first', true)
            ->where('values.tens_joiner', ' ')->where('values.amount_template', ':amount')->where('values.minor_template', ':major :minor')
            ->where('values.scales.thousand', ['one' => '', 'two' => '', 'few' => '', 'many' => ''])
            ->where('values.currencies', [])
            ->where('preview.0', ['number' => '1', 'words' => null])
            ->where('currencies', fn ($codes) => collect($codes)->contains('IQD') && collect($codes)->contains('USD'))
            ->where('previewUrl', '/next/owner/number-words/preview')
            ->where('saveUrl', '/next/owner/number-words/ckb'));

        $this->get(self::URL.'?locale=en')->assertInertia(fn (Assert $page) => $page->where('locale', 'en')->where('dir', 'ltr')
            ->where('values.tens_joiner', '-')->where('values.amount_template', ':amount only')
            ->where('values.currencies.0.code', 'IQD')->where('values.currencies.0.major.many', 'Iraqi dinars')
            ->where('preview.9', ['number' => '1,001,001', 'words' => 'one million one thousand one'])
            ->where('saveUrl', '/next/owner/number-words/en'));

        // An unknown language opens Kurdish rather than failing.
        $this->get(self::URL.'?locale=xx')->assertOk()->assertInertia(fn (Assert $page) => $page->where('locale', 'ckb'));
    }

    public function test_the_preview_says_the_unsaved_words_keeping_the_spaces_of_joining_words(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->sendJson('POST', self::URL.'/preview', $this->words() + ['tens_first' => false, 'tens_joiner' => ' and ', 'scale_joiner' => ' & ', 'hundreds_joiner' => ' '])
            ->assertOk()
            ->assertJsonPath('preview.3', ['number' => '21', 'words' => 'w1 and w20'])
            ->assertJsonPath('preview.4', ['number' => '105', 'words' => 'w100 w5'])
            ->assertJsonPath('preview.5', ['number' => '1,000', 'words' => 'w1']);
    }

    public function test_the_zanix_team_writes_the_rules_and_saves_them_as_typed(): void
    {
        $owner = $this->signIn(OwnerRole::Support);

        $this->sendJson('PUT', self::URL.'/ar', $this->words() + [
            'tens_first' => false, 'tens_joiner' => ' و ', 'hundreds_joiner' => ' و ', 'scale_joiner' => ' و ',
            'scales' => ['thousand' => ['one' => 'ألف', 'two' => 'ألفان', 'few' => 'آلاف', 'many' => 'ألف'], 'million' => ['one' => '', 'two' => '', 'few' => '', 'many' => 'مليون']],
            'amount_template' => 'فقط :amount لا غير', 'minor_template' => ':major و :minor',
            'currencies' => [['code' => 'IQD', 'major' => ['one' => 'دينار', 'two' => '', 'few' => '', 'many' => 'دينار'], 'minor' => ['many' => 'فلس']]],
        ])->assertSessionHasNoErrors()->assertRedirect('/next/owner/number-words?locale=ar');

        $this->assertSame(['success', 'Saved. Prints in this language now show amounts in words.'], $this->notice());
        $saved = NumberWordRules::query()->find('ar');
        $this->assertSame($owner->id, $saved->updated_by);
        $this->assertSame([' و ', ' و ', ' و ', false], [$saved->rules['tens_joiner'], $saved->rules['hundreds_joiner'], $saved->rules['scale_joiner'], $saved->rules['tens_first']]);
        $this->assertSame('w1 و w20', app(NumberWords::class)->number(21, $saved->rules));
        $this->assertEquals(['one' => '', 'two' => '', 'few' => '', 'many' => ''], $saved->rules['scales']['billion']);
        $this->assertEquals(['one' => '', 'two' => '', 'few' => '', 'many' => 'فلس'], $saved->rules['currencies']['IQD']['minor']);

        $this->get(self::URL.'?locale=ar')->assertInertia(fn (Assert $page) => $page->where('values.tens_joiner', ' و ')
            ->where('values.currencies.0.code', 'IQD')->where('values.amount_template', 'فقط :amount لا غير'));
    }

    public function test_missing_words_and_bad_currencies_are_shown_at_their_fields(): void
    {
        $this->signIn(OwnerRole::Owner);
        $words = $this->words();
        $words['ones'][5] = ' ';
        $words['hundreds'][2] = '';

        $this->from(self::URL.'?locale=ckb')->sendJson('PUT', self::URL.'/ckb', $words + [
            'tens_first' => true, 'amount_template' => '', 'minor_template' => ':major :minor',
            'currencies' => [['code' => 'IQD'], ['code' => 'IQD'], ['code' => 'ZZZ'], ['code' => '']],
        ])->assertRedirect('/next/owner/number-words?locale=ckb')
            ->assertSessionHasErrors(['ones.5', 'hundreds.2', 'amount_template', 'currencies.1.code', 'currencies.2.code', 'currencies.3.code']);

        $errors = session('errors');
        $this->assertSame('Write 5 in words. Every number from 0 to 19, every ten and every hundred is needed.', $errors->first('ones.5'));
        $this->assertSame('Write 300 in words. Every number from 0 to 19, every ten and every hundred is needed.', $errors->first('hundreds.2'));
        $this->assertSame('Write the whole sentence, with :amount where the amount and its currency go. For example ":amount only".', $errors->first('amount_template'));
        $this->assertSame('IQD is named twice. Keep one row for it and remove the other.', $errors->first('currencies.1.code'));
        $this->assertSame('"ZZZ" is not a currency code. Choose one from the list.', $errors->first('currencies.2.code'));
        $this->assertSame('Choose the currency of each row of currency names, or remove the row.', $errors->first('currencies.3.code'));
        $this->assertNull(NumberWordRules::query()->find('ckb'));
    }

    public function test_only_the_owner_and_support_write_number_words(): void
    {
        $this->signIn(OwnerRole::Finance);

        $this->get(self::URL)->assertForbidden()->assertSee('Only the owner and support staff can write amounts in words.');
        $this->postJson(self::URL.'/preview', $this->words())->assertForbidden();
        $this->sendJson('PUT', self::URL.'/ckb', $this->words() + ['amount_template' => ':amount', 'minor_template' => ':major :minor'])->assertForbidden();
        $this->assertNull(NumberWordRules::query()->find('ckb'));

        $this->signIn(OwnerRole::Owner);
        $this->sendJson('PUT', self::URL.'/xx', $this->words() + ['amount_template' => ':amount', 'minor_template' => ':major :minor'])->assertNotFound();
    }

    public function test_the_old_address_leads_to_the_react_screen(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->get('http://zanix.test/owner/number-words')->assertRedirect('/next/owner/number-words');
        $this->assertSame('http://zanix.test/next/owner/number-words', NumberWordsEditor::getUrl());
    }

    /** @return array{ones: list<string>, tens: list<string>, hundreds: list<string>} stand-in words: the structure is what's tested */
    private function words(): array
    {
        return [
            'ones' => array_map(fn ($n) => "w{$n}", range(0, 19)),
            'tens' => array_map(fn ($n) => 'w'.($n * 10), range(2, 9)),
            'hundreds' => array_map(fn ($n) => 'w'.($n * 100), range(1, 9)),
        ];
    }

    /** A JSON body as Inertia sends it (the controller reads it as sent, spaces and all). */
    private function sendJson(string $method, string $url, array $data): TestResponse
    {
        return $this->json($method, $url, $data, ['Accept' => 'text/html, application/xhtml+xml', 'X-Inertia' => 'true']);
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }

    /** @return array{0: string, 1: string} the level and title of the last notice, which is then forgotten */
    private function notice(): array
    {
        $notice = collect(session(NoticeDisplay::SESSION_KEY))->last();
        session()->forget(NoticeDisplay::SESSION_KEY);

        return [$notice['level'] ?? '', $notice['title'] ?? ''];
    }
}

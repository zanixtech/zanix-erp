<?php

namespace Tests\Feature\Owner;

use App\Enums\OwnerRole;
use App\Filament\Owner\Pages\Translations;
use App\I18n\TranslationEditor;
use App\Models\OwnerUser;
use App\Models\Translation;
use App\Models\TranslationKey;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Translations (spec §4.3) on React. */
class OwnerTranslationsScreenTest extends MetadataTestCase
{
    private const URL = 'http://zanix.test/next/owner/translations';

    protected function setUp(): void
    {
        parent::setUp();
        tenancy()->end();
        $this->withoutVite();
    }

    public function test_the_list_shows_missing_strings_first_with_the_coverage_line(): void
    {
        $this->signIn(OwnerRole::Owner);
        $save = $this->key('', '*', 'Save', 'Save');
        $email = $this->key('filament-panels', 'auth/pages/login', 'form.email.label', 'Email address');
        $required = $this->key('', 'validation', 'required', 'The :attribute field is required.');
        $this->key('', '*', 'Gone', 'Gone')->update(['last_seen_at' => null]);
        app(TranslationEditor::class)->save($save, 'ckb', 'پاشەکەوت', null);

        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Translations')
            ->where('locale', 'ckb')
            ->where('languages', [['value' => 'ckb', 'label' => 'کوردی (سۆرانی)'], ['value' => 'ar', 'label' => 'العربية']])
            ->where('languageName', 'کوردی (سۆرانی)')
            ->where('dir', 'rtl')
            ->where('coverage', '33% done: 1 of 3 strings translated, 0 out of date (the English changed since).')
            ->where('filters', ['status' => 'missing', 'part' => 'all', 'search' => '', 'perPage' => 25])
            ->where('url', '/next/owner/translations')
            ->where('strings.total', 2)
            ->where('strings.rows.0', ['id' => $email->id, 'source' => 'Email address', 'description' => 'filament-panels::auth/pages/login.form.email.label', 'value' => '', 'status' => 'missing'])
            ->where('strings.rows.1.id', $required->id)
            ->where('strings.rows.1.description', 'validation.required'));

        $this->get(self::URL.'?status=done')->assertInertia(fn (Assert $page) => $page->where('strings.total', 1)
            ->where('strings.rows.0', ['id' => $save->id, 'source' => 'Save', 'description' => null, 'value' => 'پاشەکەوت', 'status' => 'done']));
        $this->get(self::URL.'?status=all')->assertInertia(fn (Assert $page) => $page->where('strings.total', 3)->where('strings.rows.0.id', $save->id));
        $this->get(self::URL.'?status=all&part=zanix')->assertInertia(fn (Assert $page) => $page->where('strings.total', 1)->where('strings.rows.0.id', $save->id));
        $this->get(self::URL.'?status=all&part=laravel')->assertInertia(fn (Assert $page) => $page->where('strings.total', 1)->where('strings.rows.0.id', $required->id));
        $this->get(self::URL.'?status=all&part=filament')->assertInertia(fn (Assert $page) => $page->where('strings.total', 1)->where('strings.rows.0.id', $email->id));
        $this->get(self::URL.'?status=all&search=EMAIL')->assertInertia(fn (Assert $page) => $page->where('filters.search', 'EMAIL')->where('strings.total', 1));
        $this->get(self::URL.'?status=nonsense&part=nonsense&per_page=7')->assertInertia(fn (Assert $page) => $page
            ->where('filters', ['status' => 'missing', 'part' => 'all', 'search' => '', 'perPage' => 25]));
    }

    public function test_the_language_comes_from_the_address_and_english_falls_back(): void
    {
        $this->signIn(OwnerRole::Support);
        $key = $this->key('', '*', 'Save', 'Save');
        $translation = Translation::query()->create(['translation_key_id' => $key->id, 'locale' => 'ar', 'value' => 'حفظ', 'source_hash' => $key->source_hash, 'origin' => Translation::FILE]);

        $this->get(self::URL.'?locale=ar&status=all')->assertOk()->assertInertia(fn (Assert $page) => $page->where('locale', 'ar')
            ->where('languageName', 'العربية')->where('strings.rows.0.status', 'file')->where('strings.rows.0.value', 'حفظ'));
        $translation->update(['source_hash' => md5('Older English')]);
        $this->get(self::URL.'?locale=ar&status=outdated')->assertInertia(fn (Assert $page) => $page->where('strings.total', 1)
            ->where('strings.rows.0.status', 'outdated')
            ->where('coverage', '0% done: 1 of 1 strings translated, 1 out of date (the English changed since).'));

        $this->get(self::URL.'?locale=en')->assertInertia(fn (Assert $page) => $page->where('locale', 'ckb'));
        $this->get(self::URL.'?locale=xx')->assertInertia(fn (Assert $page) => $page->where('locale', 'ckb'));
    }

    public function test_the_list_pages_by_25_50_or_100(): void
    {
        $this->signIn(OwnerRole::Owner);
        foreach (range(1, 30) as $i) {
            $this->key('', '*', "String {$i}", "String {$i}");
        }

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('strings.total', 30)->count('strings.rows', 25)
            ->where('strings.rows.0.source', 'String 1')->where('strings.lastPage', 2));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->count('strings.rows', 5)->where('strings.rows.0.source', 'String 26'));
        $this->get(self::URL.'?per_page=50')->assertInertia(fn (Assert $page) => $page->where('filters.perPage', 50)->count('strings.rows', 30));
    }

    public function test_a_translation_is_saved_and_answers_with_the_new_status_and_coverage(): void
    {
        $owner = $this->signIn(OwnerRole::Owner);
        $key = $this->key('', '*', 'Hello, :name', 'Hello, :name');
        $this->key('', '*', 'Save', 'Save');

        $this->putJson(self::URL."/{$key->id}", ['locale' => 'ckb', 'value' => ' سڵاو :name '])->assertOk()->assertExactJson([
            'id' => $key->id, 'source' => 'Hello, :name', 'description' => null, 'value' => 'سڵاو :name', 'status' => 'done',
            'coverage' => '50% done: 1 of 2 strings translated, 0 out of date (the English changed since).',
        ]);
        $saved = Translation::query()->where(['translation_key_id' => $key->id, 'locale' => 'ckb'])->sole();
        $this->assertSame([Translation::MANUAL, $owner->id], [$saved->origin, $saved->updated_by]);

        // A placeholder left out: refused with the reason, nothing changes.
        $this->putJson(self::URL."/{$key->id}", ['locale' => 'ckb', 'value' => 'سڵاو'])->assertUnprocessable()
            ->assertJsonPath('errors.value.0', 'Keep :name in the translation exactly as in English; Zanix replaces them with names and numbers.');
        $this->assertSame('سڵاو :name', $saved->refresh()->value);

        $this->putJson(self::URL."/{$key->id}", ['locale' => 'en', 'value' => 'Hi :name'])->assertUnprocessable()
            ->assertJsonPath('errors.locale.0', 'Choose a language other than English.');
        $this->putJson(self::URL."/{$key->id}", ['value' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('locale');

        // Emptying the box takes the translation away.
        $this->putJson(self::URL."/{$key->id}", ['locale' => 'ckb', 'value' => ''])->assertOk()->assertJson(['value' => '', 'status' => 'missing']);
        $this->assertFalse(Translation::query()->where(['translation_key_id' => $key->id, 'locale' => 'ckb'])->exists());

        $this->putJson(self::URL.'/999999', ['locale' => 'ckb', 'value' => 'x'])->assertNotFound()
            ->assertJsonPath('message', 'This string is no longer in the product. Open the translation list again.');
    }

    public function test_finance_never_edits_translations_and_the_old_address_moves(): void
    {
        $key = $this->key('', '*', 'Save', 'Save');
        $this->signIn(OwnerRole::Finance);

        $this->get(self::URL)->assertForbidden()->assertSee('Only the owner and support staff can edit translations');
        $this->putJson(self::URL."/{$key->id}", ['locale' => 'ckb', 'value' => 'پاشەکەوت'])->assertForbidden();
        $this->assertFalse(Translation::query()->where('translation_key_id', $key->id)->exists());
        $this->assertFalse(Translations::canAccess());

        $this->signIn(OwnerRole::Owner);
        $this->assertTrue(Translations::canAccess());
        $this->assertSame('http://zanix.test/next/owner/translations', Translations::getUrl());
        $this->get('http://zanix.test/owner/translations?locale=ar')->assertRedirect('/next/owner/translations?locale=ar');
    }

    private function key(string $namespace, string $group, string $key, string $source): TranslationKey
    {
        return TranslationKey::query()->create([
            'namespace' => $namespace, 'group' => $group, 'key' => $key, 'key_hash' => md5($namespace.$group.$key),
            'source' => $source, 'source_hash' => md5($source), 'last_seen_at' => now(),
        ]);
    }

    private function signIn(OwnerRole $role): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role, 'name' => ucfirst($role->value)]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }
}

<?php

namespace Tests\Feature\I18n;

use App\I18n\TranslationEditor;
use App\I18n\TranslationScanner;
use App\Models\DocType;
use App\Models\Language;
use App\Models\OwnerUser;
use App\Models\Translation;
use App\Models\TranslationKey;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class I18nTest extends MetadataTestCase
{
    public function test_the_three_launch_languages_exist_with_their_direction(): void
    {
        $this->assertSame(['en' => 'ltr', 'ckb' => 'rtl', 'ar' => 'rtl'], Language::enabled()->pluck('direction', 'code')->all());
    }

    public function test_translations_from_the_database_replace_shipped_ones_at_once(): void
    {
        $key = $this->key('', 'validation', 'accepted', 'The :attribute field must be accepted.');
        app()->setLocale('ckb');
        $shipped = __('validation.accepted', ['attribute' => 'مەرج']);

        app(TranslationEditor::class)->save($key, 'ckb', ':attribute دەبێت قبووڵ بکرێت.', null);

        $this->assertNotSame('مەرج دەبێت قبووڵ بکرێت.', $shipped);
        $this->assertSame('مەرج دەبێت قبووڵ بکرێت.', __('validation.accepted', ['attribute' => 'مەرج']));
    }

    public function test_zanix_sentences_are_translated_by_their_english_text(): void
    {
        $key = $this->key('', '*', 'Changes saved.', 'Changes saved.');
        app(TranslationEditor::class)->save($key, 'ar', 'تم حفظ التغييرات.', null);

        $this->assertSame('تم حفظ التغييرات.', __('Changes saved.', [], 'ar'));
        $this->assertSame('Changes saved.', __('Changes saved.', [], 'en'));
    }

    public function test_a_new_right_to_left_language_needs_no_code(): void
    {
        Language::query()->create(['code' => 'fa', 'name' => 'Persian', 'native_name' => 'فارسی', 'direction' => 'rtl', 'sort' => 4]);
        Language::flush();

        $this->assertSame('rtl', Language::directionOf('fa'));
        $this->assertSame('ltr', Language::directionOf('en'));
    }

    public function test_each_user_sees_their_own_language_and_direction(): void
    {
        $this->withoutVite();
        $this->admin->update(['locale' => 'ckb']);

        $this->get('http://acme.zanix.test/next/d/company')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('lang="ckb"', false)
            ->assertSee('Noto Sans Arabic', false);
    }

    public function test_a_disabled_language_falls_back_to_english(): void
    {
        $this->withoutVite();
        Language::query()->whereKey('ar')->update(['is_enabled' => false]);
        Language::flush();
        $this->admin->update(['locale' => 'ar']);

        $this->get('http://acme.zanix.test/next/d/company')->assertOk()->assertSee('dir="ltr"', false)->assertSee('lang="en"', false);
    }

    public function test_standard_labels_use_the_product_translation_and_a_company_can_override(): void
    {
        $key = $this->key('', '*', 'Company Name', 'Company Name');
        app(TranslationEditor::class)->save($key, 'ckb', 'ناوی کۆمپانیا', null);
        app()->setLocale('ckb');

        $field = DocType::named('company')->field('name');
        $this->assertSame('ناوی کۆمپانیا', $field->displayLabel());

        $field->update(['label' => ['en' => 'Company Name', 'ckb' => 'ناوی دامەزراوە']]);
        $this->assertSame('ناوی دامەزراوە', $field->fresh()->displayLabel());
    }

    public function test_translations_must_keep_placeholders(): void
    {
        $key = $this->key('', '*', ':attribute is required. Enter a value for it.', ':attribute is required. Enter a value for it.');

        try {
            app(TranslationEditor::class)->save($key, 'ckb', 'پێویستە.', null);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame('Keep :attribute in the translation exactly as in English; Zanix replaces them with names and numbers.', $e->errors()['value'][0]);
        }

        app(TranslationEditor::class)->save($key, 'ckb', ':attribute پێویستە. بەهایەک بنووسە.', null);
        $this->assertSame('ناو پێویستە. بەهایەک بنووسە.', __(':attribute is required. Enter a value for it.', ['attribute' => 'ناو'], 'ckb'));
    }

    public function test_the_scanner_collects_every_string_and_never_overwrites_people(): void
    {
        $result = app(TranslationScanner::class)->scan();

        $this->assertGreaterThan(1000, $result['keys']);
        $this->assertTrue(TranslationKey::query()->where(['namespace' => '', 'group' => '*', 'key' => 'Changes saved.'])->exists(), 'Zanix strings');
        $this->assertTrue(TranslationKey::query()->where(['namespace' => '', 'group' => 'validation', 'key' => 'required'])->exists(), 'Laravel strings');
        $required = TranslationKey::query()->where(['namespace' => '', 'group' => 'validation', 'key' => 'required'])->sole();
        $this->assertSame(Translation::FILE, Translation::query()->where(['translation_key_id' => $required->id, 'locale' => 'ckb'])->value('origin'), 'Zanix ships Kurdish for Laravel\'s messages');

        app(TranslationEditor::class)->save($required, 'ckb', ':attribute پێویستە.', null);
        app(TranslationScanner::class)->scan();
        $this->assertSame(':attribute پێویستە.', Translation::query()->where(['translation_key_id' => $required->id, 'locale' => 'ckb'])->value('value'));
    }

    public function test_zanix_ships_kurdish_for_its_screens_form_labels_and_choices_and_people_still_win(): void
    {
        app(TranslationScanner::class)->scan();
        $label = TranslationKey::query()->where(['namespace' => '', 'group' => '*', 'key' => 'Grand Total (Company Currency)'])->first();
        $this->assertNotNull($label, 'Form labels declared in doc types are in the catalogue');
        $this->assertTrue(TranslationKey::query()->where(['namespace' => '', 'group' => '*', 'key' => 'Credit on account'])->exists(), 'and so are select choices');
        $this->assertSame(['کۆی گشتی (دراوی کۆمپانیا)', Translation::FILE], array_values(Translation::query()->where(['translation_key_id' => $label->id, 'locale' => 'ckb'])->first(['value', 'origin'])->toArray()));
        $this->assertSame('پسوولەی فرۆشتن', __('Sales Invoice', [], 'ckb'));
        $this->assertSame('پرسیار دەربارەی ئەم مەرجانە: بنووسە بۆ info@example.com.', __('Questions about these Terms: write to :email.', ['email' => 'info@example.com'], 'ckb'), 'The legal pages too, with the company details filled in');
        app()->setLocale('ckb');
        $this->assertSame(['Credit on account' => 'باڵانس لەسەر هەژمار', 'Refund' => 'گەڕاندنەوەی پارە'],
            DocType::named('sales_return')->fields()->where('fieldname', 'refund_mode')->sole()->selectChoices(), 'Choices show in the user\'s language; the value saved stays English');
        app()->setLocale('en');

        app(TranslationEditor::class)->save($label, 'ckb', 'کۆی گشتی بە دیناری عێراقی', null);
        app(TranslationScanner::class)->scan();
        $this->assertSame('کۆی گشتی بە دیناری عێراقی', __('Grand Total (Company Currency)', [], 'ckb'), 'A person\'s wording is never overwritten');
    }

    public function test_the_shipped_kurdish_keeps_every_placeholder_and_plural_and_uses_0_to_9(): void
    {
        $file = json_decode((string) file_get_contents(resource_path('translations/ckb.json')), true, flags: JSON_THROW_ON_ERROR);
        $placeholders = fn (string $s) => collect(preg_match_all('/:[a-z_]+/', $s, $m) ? $m[0] : [])->sort()->values()->all();

        $this->assertGreaterThan(2500, count($file['*']));
        foreach ($file['*'] as $english => $kurdish) {
            $this->assertSame($placeholders($english), $placeholders($kurdish), "Placeholders of \"{$english}\"");
            $this->assertSame(substr_count($english, '|'), substr_count($kurdish, '|'), "Plural forms of \"{$english}\"");
        }
        foreach ($file as $group => $lines) {
            foreach ($lines as $key => $kurdish) {
                // Zanix's sentences are imported from "*" only: one left in Laravel's groups would never show.
                $group === '*' || $this->assertMatchesRegularExpression('/^[a-z0-9_.\-]+$/', (string) $key, "\"{$key}\" belongs under \"*\", not \"{$group}\"");
                $this->assertDoesNotMatchRegularExpression('/[٠-٩۰-۹]/u', $kurdish, "{$group} {$key}: digits are 0-9 everywhere");
            }
        }
    }

    public function test_coverage_counts_translated_and_out_of_date_strings(): void
    {
        $a = $this->key('', '*', 'Save', 'Save');
        $b = $this->key('', '*', 'Cancel', 'Cancel');
        $this->key('', '*', 'Delete', 'Delete');
        $editor = app(TranslationEditor::class);
        $editor->save($a, 'ar', 'حفظ', null);
        $editor->save($b, 'ar', 'إلغاء', null);
        $b->update(['source' => 'Cancel it', 'source_hash' => md5('Cancel it')]);

        $this->assertSame(['total' => 3, 'translated' => 2, 'outdated' => 1, 'percent' => 33], $editor->coverage('ar'));
    }

    public function test_the_zanix_team_translates_in_the_owner_portal(): void
    {
        tenancy()->end();
        $this->withoutVite();
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');
        $key = $this->key('', '*', 'Changes saved.', 'Changes saved.');

        $this->get('http://zanix.test/next/owner/translations?locale=ckb')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Owner/Translations')->where('strings.rows.0.source', 'Changes saved.'));
        $this->putJson("http://zanix.test/next/owner/translations/{$key->id}", ['locale' => 'ckb', 'value' => 'گۆڕانکارییەکان پاشەکەوت کران.'])
            ->assertOk()->assertJson(['status' => 'done']);

        $saved = Translation::query()->where(['translation_key_id' => $key->id, 'locale' => 'ckb'])->sole();
        $this->assertSame('گۆڕانکارییەکان پاشەکەوت کران.', $saved->value);
        $this->assertSame($owner->id, $saved->updated_by);
    }

    public function test_company_admins_translate_their_form_labels(): void
    {
        $field = DocType::named('company')->field('tax_id');

        $this->putJson("http://acme.zanix.test/next/settings/form-labels/{$field->id}", ['locale' => 'ar', 'value' => ' الرقم الضريبي '])
            ->assertOk()->assertJson(['value' => 'الرقم الضريبي']);
        $this->assertSame('الرقم الضريبي', $field->fresh()->label['ar']);

        $this->putJson("http://acme.zanix.test/next/settings/form-labels/{$field->id}", ['locale' => 'ar', 'value' => ''])->assertOk();
        $this->assertArrayNotHasKey('ar', $field->fresh()->label, 'Empty goes back to Zanix\'s own translation');
        $this->putJson("http://acme.zanix.test/next/settings/form-labels/{$field->id}", ['locale' => 'en', 'value' => 'Tax'])->assertUnprocessable();
    }

    private function key(string $namespace, string $group, string $key, string $source): TranslationKey
    {
        return TranslationKey::query()->create([
            'namespace' => $namespace, 'group' => $group, 'key' => $key, 'key_hash' => md5($key),
            'source' => $source, 'source_hash' => md5($source), 'last_seen_at' => now(),
        ]);
    }
}

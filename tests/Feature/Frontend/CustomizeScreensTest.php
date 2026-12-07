<?php

namespace Tests\Feature\Frontend;

use App\Filament\App\Pages\CustomizeForm;
use App\Filament\App\Pages\HelpPage;
use App\Filament\App\Pages\TranslateLabels;
use App\Metadata\CustomFieldManager;
use App\Metadata\DefaultScope;
use App\Metadata\FieldDefaults;
use App\Models\DocType;
use App\Permissions\UserManager;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

/** Form labels, Customize form and the Learning Hub on the React screens (spec §4.2, §4.3, §9.2). */
class CustomizeScreensTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_administrators_translate_form_labels_with_zanix_s_own_as_the_hint(): void
    {
        $props = $this->props(self::APP.'/next/settings/form-labels');
        $this->assertSame(['ckb', 'ar'], array_column($props['languages'], 'code'), 'Every enabled language but English');
        $this->assertSame(50, count($props['fields']['rows']));

        $company = DocType::named('company');
        $rows = $this->props(self::APP.'/next/settings/form-labels?'.http_build_query(['form' => $company->id, 'search' => 'tax']))['fields']['rows'];
        $taxId = collect($rows)->firstWhere('english', 'Tax ID');
        $this->assertSame('Company', $taxId['form']);
        $this->assertSame(['ckb' => '', 'ar' => ''], $taxId['labels']);
        $this->assertSame(__('Tax ID', [], 'ckb'), $taxId['zanix']['ckb']);

        $this->putJson(self::APP.$taxId['saveUrl'], ['locale' => 'ckb', 'value' => str_repeat('x', 141)])->assertJsonValidationErrors('value');
        $this->putJson(self::APP.$taxId['saveUrl'], ['locale' => 'ckb', 'value' => 'ژمارەی باج'])->assertOk();
        $this->assertSame('ژمارەی باج', $company->field('tax_id')->fresh()->label['ckb']);

        app(CustomFieldManager::class)->add($company, ['label' => 'Region', 'fieldtype' => 'data']);
        $region = collect($this->props(self::APP.'/next/settings/form-labels?search=region')['fields']['rows'])->sole();
        $this->assertTrue($region['custom'], 'Custom fields are translated here too');
    }

    public function test_administrators_add_rename_and_reorder_fields(): void
    {
        $props = $this->props(self::APP.'/next/customize-form/company');
        $this->assertSame('Company', $props['docType']['label']);
        $this->assertSame('/next/customize-form/company/fields', $props['urls']['add']);
        $this->assertNotContains('table', array_column($props['fieldTypes'], 'value'));
        $this->assertNotContains('password', array_column($props['fieldTypes'], 'value'));
        $taxId = collect($props['fields'])->firstWhere('fieldname', 'tax_id');
        $this->assertSame([false, false, true], [$taxId['custom'], $taxId['canIndex'], $taxId['hasColumn']]);

        $this->post(self::APP.'/next/customize-form/company/fields', ['label' => 'Size', 'fieldtype' => 'select', 'options' => ''])->assertSessionHasErrors('options');
        $this->post(self::APP.'/next/customize-form/company/fields', ['label' => 'Region', 'fieldtype' => 'data', 'insert_after' => 'tax_id', 'description' => '', 'in_list_view' => true])
            ->assertSessionHasNoErrors();
        $region = DocType::named('company')->field('custom_region');
        $this->assertTrue($region->in_list_view);
        $this->assertSame(DocType::named('company')->field('tax_id')->position + 1, $region->position, 'Placed after the tax ID');

        $this->put(self::APP.$taxId['url'], ['label' => 'VAT number', 'description' => 'On every invoice', 'default_value' => '', 'is_required' => false, 'is_hidden' => true, 'in_list_view' => false, 'in_filter' => false])
            ->assertSessionHasNoErrors();
        $field = DocType::named('company')->field('tax_id');
        $this->assertSame(['VAT number', 'On every invoice', true], [$field->label['en'], $field->description['en'], $field->is_hidden]);
        $this->assertContains('label', $field->customized, 'Updates keep the change');

        $name = collect($props['fields'])->firstWhere('fieldname', 'name');
        $this->put(self::APP.$name['url'], ['label' => 'Company Name', 'is_required' => true, 'is_hidden' => true])
            ->assertSessionHasErrors(['is_hidden' => 'Company Name is required, so it cannot be hidden. Make it optional first, or keep it visible.']);
        $this->put(self::APP.$name['url'], ['label' => ''])->assertSessionHasErrors('label');

        $order = collect($this->props(self::APP.'/next/customize-form/company')['fields'])->pluck('fieldname')->all();
        $moved = array_values(array_diff($order, ['custom_region']));
        array_unshift($moved, 'custom_region');
        $this->post(self::APP.'/next/customize-form/company/order', ['order' => $moved])->assertRedirect();
        $this->assertSame('custom_region', collect($this->props(self::APP.'/next/customize-form/company')['fields'])->first()['fieldname']);
        $this->post(self::APP.'/next/customize-form/company/order', ['order' => ['nothing_here']])->assertStatus(422);
    }

    public function test_custom_fields_are_removed_and_restored_with_their_data(): void
    {
        $region = app(CustomFieldManager::class)->add(DocType::named('company'), ['label' => 'Region', 'fieldtype' => 'data']);
        $standard = DocType::named('company')->field('tax_id');

        $this->delete(self::APP."/next/customize-form/company/fields/{$standard->id}")->assertSessionHasErrors('fieldname');
        $this->delete(self::APP."/next/customize-form/company/fields/{$region->id}")->assertRedirect();
        $this->assertTrue($region->fresh()->is_archived);
        $this->assertNotContains('custom_region', array_column($this->props(self::APP.'/next/customize-form/company')['fields'], 'fieldname'));
        $removed = $this->props(self::APP.'/next/customize-form/company?removed=1');
        $this->assertSame(['custom_region'], array_column($removed['fields'], 'fieldname'));

        $this->post(self::APP."/next/customize-form/company/fields/{$region->id}/restore")->assertRedirect();
        $this->assertFalse($region->fresh()->is_archived);
        $this->delete(self::APP.'/next/customize-form/company/fields/999999')->assertNotFound();
    }

    public function test_administrators_set_defaults_for_one_company(): void
    {
        $company = DocType::named('company');
        $props = $this->props(self::APP.'/next/customize-form/company');
        $this->assertSame((string) $this->company->id, $props['company']);
        $this->assertContains('tax_id', array_column($props['defaultFields'], 'name'));
        $this->assertNotContains('company_id', array_column($props['defaultFields'], 'name'));

        $this->put(self::APP.'/next/customize-form/company/defaults', ['company_id' => $this->company->id, 'defaults' => ['tax_id' => 'T-1', 'stock_valuation_method' => 'Moving Average']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['stock_valuation_method' => 'Moving Average', 'tax_id' => 'T-1'], collect(app(FieldDefaults::class)->at($company, DefaultScope::Company, $this->company->id))->sortKeys()->all());
        $this->assertSame('T-1', $this->props(self::APP.'/next/customize-form/company')['companyDefaults'][(string) $this->company->id]['tax_id']);

        $this->put(self::APP.'/next/customize-form/company/defaults', ['company_id' => $this->company->id, 'defaults' => ['tax_id' => '']])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('tax_id', app(FieldDefaults::class)->at($company, DefaultScope::Company, $this->company->id), 'Empty removes it');
        $this->put(self::APP.'/next/customize-form/company/defaults', ['company_id' => 999999])->assertSessionHasErrors('company_id');
    }

    public function test_only_administrators_customize_forms_and_labels(): void
    {
        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));

        $this->get(self::APP.'/next/customize-form/company')->assertForbidden();
        $this->get(self::APP.'/next/settings/form-labels')->assertForbidden();
        $this->putJson(self::APP.'/next/settings/form-labels/1', ['locale' => 'ar', 'value' => 'x'])->assertForbidden();
        $this->get(self::APP.'/next/help/invoices')->assertOk();
    }

    public function test_the_old_addresses_lead_to_react(): void
    {
        $this->get(self::APP.'/settings/form-labels')->assertRedirect('/next/settings/form-labels');
        $this->get(self::APP.'/customize-form/company')->assertRedirect('/next/customize-form/company');
        $this->get(self::APP.'/help/pos')->assertRedirect('/next/help/pos');
        $this->assertSame(self::APP.'/next/settings/form-labels', TranslateLabels::getUrl());
        $this->assertSame(self::APP.'/next/customize-form/company', CustomizeForm::getUrl(['doctype' => 'company']));
        $this->assertSame(self::APP.'/next/help/pos', HelpPage::urlFor('pos'));
        $this->get(self::APP.'/next/customize-form/nothing')->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$props) {
            $props = $page->toArray()['props'];
        });

        return $props;
    }
}

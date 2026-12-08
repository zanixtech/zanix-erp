<?php

namespace Tests\Feature\Metadata;

use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Metadata\UserFormPreferences;
use App\Models\Company;
use App\Models\DocType;
use App\Models\NamingSeries;
use App\Models\User;
use App\Permissions\RoleManager;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

class DocumentPagesTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_the_list_page_shows_records_of_any_doc_type(): void
    {
        $second = Company::query()->create(['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);

        $this->get(self::APP.'/next/d/company')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Documents/Index')
            ->where('docType.label', 'Company')
            ->where('list.total', 2)
            ->etc());
        $this->assertSame([$second->id], array_column($this->props(self::APP.'/next/d/company?q=Second')['list']['rows'], 'id'));
    }

    public function test_a_record_is_created_through_the_generic_form(): void
    {
        $this->get(self::APP.'/next/d/company/new')->assertOk();

        $this->post(self::APP.'/next/d/company', ['values' => ['name' => 'Jaff Home', 'abbreviation' => 'JH', 'default_currency_id' => $this->currencyId('IQD')]])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('companies', ['name' => 'Jaff Home', 'abbreviation' => 'JH'], 'tenant');
    }

    public function test_validation_errors_appear_at_the_field(): void
    {
        $this->post(self::APP.'/next/d/company', ['values' => ['name' => 'Acme Trading', 'abbreviation' => '', 'default_currency_id' => $this->currencyId('IQD')]])
            ->assertSessionHasErrors([
                'values.name' => 'Company Name "Acme Trading" is already used by another Company. Enter a different value.',
                'values.abbreviation' => 'Abbreviation is required. Enter a value for it.',
            ]);
    }

    public function test_a_record_is_edited_through_the_generic_form(): void
    {
        $url = self::APP.'/next/d/company/'.$this->company->id;
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('values.name', 'Acme Trading')->etc());

        $this->put($url, ['values' => ['tax_id' => '123456789']])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('123456789', $this->company->fresh()->tax_id);
    }

    public function test_series_documents_get_a_number_and_defaults_on_the_form(): void
    {
        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.YYYY.-.####']);

        $values = $this->props(self::APP.'/next/d/test_order/new')['values'];
        $this->assertSame(['Draft', now()->toDateString()], [$values['status'], $values['posting_date']]);
        $this->assertEquals($this->company->id, $values['company_id']);

        $this->post(self::APP.'/next/d/test_order', ['values' => array_merge($values, ['customer_name' => 'Jaff Home', 'amount' => '1500'])])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('test_orders', ['name' => 'ORD-'.now()->year.'-0001', 'customer_name' => 'Jaff Home'], 'tenant');
    }

    public function test_lists_filter_and_show_linked_titles_without_extra_queries(): void
    {
        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.####']);
        app(CustomFieldManager::class)->update($orders->field('company_id'), ['in_list_view' => true]);
        $service = app(DocumentService::class);
        $service->create($orders, ['customer_name' => 'Paid one', 'amount' => '1', 'status' => 'Paid'], $this->admin);
        $service->create($orders, ['customer_name' => 'Draft one', 'amount' => '1'], $this->admin);

        DB::enableQueryLog();
        $list = $this->props(self::APP.'/next/d/test_order')['list'];
        $this->assertSame(2, $list['total']);
        $this->assertSame(['company_id', 'customer_name'], array_slice(array_column($list['columns'], 'key'), 2, 2));
        $this->assertSame(['Acme Trading', 'Acme Trading'], array_column(array_column($list['rows'], 'cells'), 2));

        $paid = $this->props(self::APP.'/next/d/test_order?status=Paid')['list']['rows'];
        $this->assertSame(['Paid one'], array_column(array_column($paid, 'cells'), 3));

        $companyLookups = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'select * from "companies" where "companies"."id" ='));
        $this->assertCount(0, $companyLookups, 'Linked titles come from the join, not one query per row');
    }

    public function test_hidden_fields_disappear_for_that_user_only_and_required_fields_stay(): void
    {
        app(UserFormPreferences::class)->setHiddenFields($this->admin, DocType::named('company'), ['tax_id']);

        $fields = $this->formFields(self::APP.'/next/d/company/new');
        $this->assertNotContains('tax_id', $fields);
        $this->assertContains('name', $fields);

        $other = User::query()->create(['name' => 'Other', 'email' => 'other@acme.test', 'password' => 'secret-secret', 'is_active' => true]);
        $role = app(RoleManager::class)->create('Clerk');
        app(RoleManager::class)->setPermissions($role, [DocType::named('company')->id => ['create']]);
        $other->roles()->attach($role);

        $this->flushSession();
        $this->actingAs($other);
        $this->assertContains('tax_id', $this->formFields(self::APP.'/next/d/company/new'));
    }

    public function test_the_my_form_action_saves_hidden_fields_and_my_defaults(): void
    {
        $this->post(self::APP.'/next/d/company/my-form', ['hidden' => ['tax_id'], 'defaults' => ['default_currency_id' => $this->currencyId('USD')]])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(['tax_id'], app(UserFormPreferences::class)->hiddenFields($this->admin, DocType::named('company')));
        $this->assertEquals($this->currencyId('USD'), $this->props(self::APP.'/next/d/company/new')['values']['default_currency_id']);
    }

    public function test_custom_fields_show_up_in_the_form_and_the_list(): void
    {
        app(CustomFieldManager::class)->add(DocType::named('company'), ['label' => 'Region', 'fieldtype' => 'data', 'in_list_view' => true]);

        $this->assertContains('custom_region', $this->formFields(self::APP.'/next/d/company/new'));
        $this->assertContains('custom_region', array_column($this->props(self::APP.'/next/d/company')['list']['columns'], 'key'));
    }

    public function test_admins_add_custom_fields_from_customize_form(): void
    {
        $this->post(self::APP.'/next/customize-form/company/fields', ['label' => 'Region', 'fieldtype' => 'data', 'in_filter' => true])
            ->assertSessionHasNoErrors();

        $this->assertTrue(DocType::named('company')->field('custom_region')->is_indexed);
    }

    public function test_only_admins_can_customize_forms(): void
    {
        $this->actingAs(User::query()->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret']));

        $this->get(self::APP.'/next/customize-form/company')->assertForbidden();
        $this->post(self::APP.'/next/customize-form/company/fields', ['label' => 'Region', 'fieldtype' => 'data'])->assertForbidden();
    }

    public function test_doc_types_appear_in_the_navigation(): void
    {
        $items = collect($this->props(self::APP.'/next')['sidebar'])->pluck('items')->flatten(1);

        $this->assertSame(self::APP.'/next/d/company', $items->firstWhere('label', 'Company')['url'] ?? null);
    }

    public function test_pages_answer_over_http_on_the_tenant_subdomain(): void
    {
        // Documents open on the React screens (spec §3); the old addresses lead there.
        $this->get(self::APP.'/d/company')->assertRedirect('/next/d/company');
        $this->get(self::APP.'/next/d/company')->assertOk()->assertSee('Acme Trading');
        $this->get(self::APP.'/next/d/company/new')->assertOk();
        $this->get(self::APP."/next/d/company/{$this->company->id}")->assertOk();
        $this->get(self::APP.'/customize-form/company')->assertRedirect('/next/customize-form/company');
        $this->get(self::APP.'/next/customize-form/company')->assertOk();
        $this->get(self::APP.'/next/settings/naming-series')->assertOk();
        $this->get(self::APP.'/next/d/nothing')->assertNotFound();
    }

    /** @return list<string> the fields the form shows */
    private function formFields(string $url): array
    {
        return collect($this->props($url)['layout'])->pluck('sections')->flatten(1)->pluck('columns')->flatten(2)->pluck('name')->all();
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

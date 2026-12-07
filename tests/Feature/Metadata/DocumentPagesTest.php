<?php

namespace Tests\Feature\Metadata;

use App\Filament\App\Pages\Documents\CreateDocument;
use App\Filament\App\Pages\Documents\EditDocument;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Metadata\CustomFieldManager;
use App\Metadata\DocumentService;
use App\Metadata\UserFormPreferences;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\NamingSeries;
use App\Models\User;
use App\Permissions\RoleManager;
use Livewire\Livewire;

class DocumentPagesTest extends MetadataTestCase
{
    public function test_the_list_page_shows_records_of_any_doc_type(): void
    {
        Company::query()->create(['name' => 'Second Co', 'abbreviation' => 'SC', 'default_currency_id' => $this->currencyId('USD')]);

        Livewire::test(ListDocuments::class, ['doctype' => 'company'])
            ->assertOk()
            ->assertSee('Company')
            ->assertCanSeeTableRecords(Document::for(DocType::named('company'))->newQuery()->get())
            ->searchTable('Second')
            ->assertCountTableRecords(1);
    }

    public function test_a_record_is_created_through_the_generic_form(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])
            ->assertOk()
            ->fillForm(['name' => 'Jaff Home', 'abbreviation' => 'JH', 'default_currency_id' => $this->currencyId('IQD')])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('companies', ['name' => 'Jaff Home', 'abbreviation' => 'JH'], 'tenant');
    }

    public function test_validation_errors_appear_at_the_field(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])
            ->fillForm(['name' => 'Acme Trading', 'abbreviation' => '', 'default_currency_id' => $this->currencyId('IQD')])
            ->call('create')
            ->assertHasFormErrors([
                'name' => 'Company Name "Acme Trading" is already used by another Company. Enter a different value.',
                'abbreviation' => 'Abbreviation is required. Enter a value for it.',
            ]);
    }

    public function test_a_record_is_edited_through_the_generic_form(): void
    {
        Livewire::test(EditDocument::class, ['doctype' => 'company', 'id' => $this->company->id])
            ->assertOk()
            ->assertSchemaStateSet(['name' => 'Acme Trading'])
            ->fillForm(['tax_id' => '123456789'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('123456789', $this->company->fresh()->tax_id);
    }

    public function test_series_documents_get_a_number_and_defaults_on_the_form(): void
    {
        $orders = $this->createTestOrderDocType();
        NamingSeries::query()->create(['doc_type_id' => $orders->id, 'pattern' => 'ORD-.YYYY.-.####']);

        Livewire::test(CreateDocument::class, ['doctype' => 'test_order'])
            ->assertSchemaStateSet(['status' => 'Draft', 'posting_date' => now()->toDateString(), 'company_id' => $this->company->id])
            ->fillForm(['customer_name' => 'Jaff Home', 'amount' => '1500'])
            ->call('create')
            ->assertHasNoFormErrors();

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

        \DB::enableQueryLog();
        Livewire::test(ListDocuments::class, ['doctype' => 'test_order'])
            ->assertCountTableRecords(2)
            ->assertSee('Acme Trading')
            ->filterTable('status', 'Paid')
            ->assertCountTableRecords(1)
            ->assertSee('Paid one')
            ->assertDontSee('Draft one');

        $companyLookups = collect(\DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'select * from "companies" where "companies"."id" ='));
        $this->assertCount(0, $companyLookups, 'Linked titles come from the join, not one query per row');
    }

    public function test_hidden_fields_disappear_for_that_user_only_and_required_fields_stay(): void
    {
        app(UserFormPreferences::class)->setHiddenFields($this->admin, DocType::named('company'), ['tax_id']);

        Livewire::test(CreateDocument::class, ['doctype' => 'company'])
            ->assertSchemaComponentDoesNotExist('tax_id')
            ->assertSchemaComponentExists('name');

        $other = User::query()->create(['name' => 'Other', 'email' => 'other@acme.test', 'password' => 'secret-secret']);
        $role = app(RoleManager::class)->create('Clerk');
        app(RoleManager::class)->setPermissions($role, [DocType::named('company')->id => ['create']]);
        $other->roles()->attach($role);

        $this->actingAs($other);
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])->assertSchemaComponentExists('tax_id');
    }

    public function test_the_my_form_action_saves_hidden_fields_and_my_defaults(): void
    {
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])
            ->callAction('myForm', ['hidden' => ['tax_id'], 'defaults' => ['default_currency_id' => $this->currencyId('USD')]])
            ->assertHasNoActionErrors();

        $this->assertSame(['tax_id'], app(UserFormPreferences::class)->hiddenFields($this->admin, DocType::named('company')));
        Livewire::test(CreateDocument::class, ['doctype' => 'company'])->assertSchemaStateSet(['default_currency_id' => $this->currencyId('USD')]);
    }

    public function test_custom_fields_show_up_in_the_form_and_the_list(): void
    {
        app(CustomFieldManager::class)->add(DocType::named('company'), ['label' => 'Region', 'fieldtype' => 'data', 'in_list_view' => true]);

        Livewire::test(CreateDocument::class, ['doctype' => 'company'])->assertSchemaComponentExists('custom_region');
        Livewire::test(ListDocuments::class, ['doctype' => 'company'])->assertTableColumnExists('custom_region');
    }

    public function test_admins_add_custom_fields_from_customize_form(): void
    {
        $this->withoutVite();
        $this->post('http://acme.zanix.test/next/customize-form/company/fields', ['label' => 'Region', 'fieldtype' => 'data', 'in_filter' => true])
            ->assertSessionHasNoErrors();

        $this->assertTrue(DocType::named('company')->field('custom_region')->is_indexed);
    }

    public function test_only_admins_can_customize_forms(): void
    {
        $this->actingAs(User::query()->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret']));

        $this->get('http://acme.zanix.test/next/customize-form/company')->assertForbidden();
        $this->post('http://acme.zanix.test/next/customize-form/company/fields', ['label' => 'Region', 'fieldtype' => 'data'])->assertForbidden();
    }

    public function test_doc_types_appear_in_the_navigation(): void
    {
        $labels = collect(ListDocuments::getNavigationItems())->map->getLabel()->all();

        $this->assertContains('Company', $labels);
    }

    public function test_pages_answer_over_http_on_the_tenant_subdomain(): void
    {
        $this->withoutVite();
        // Documents open on the React screens (spec §3); the old addresses lead there.
        $this->get('http://acme.zanix.test/d/company')->assertRedirect('/next/d/company');
        $this->get('http://acme.zanix.test/next/d/company')->assertOk()->assertSee('Acme Trading');
        $this->get('http://acme.zanix.test/next/d/company/new')->assertOk();
        $this->get("http://acme.zanix.test/next/d/company/{$this->company->id}")->assertOk();
        $this->get('http://acme.zanix.test/customize-form/company')->assertRedirect('/next/customize-form/company');
        $this->get('http://acme.zanix.test/next/customize-form/company')->assertOk();
        $this->get('http://acme.zanix.test/next/settings/naming-series')->assertOk();
        $this->get('http://acme.zanix.test/next/d/nothing')->assertNotFound();
    }
}

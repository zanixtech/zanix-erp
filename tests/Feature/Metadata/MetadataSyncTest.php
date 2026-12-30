<?php

namespace Tests\Feature\Metadata;

use App\Metadata\CustomFieldManager;
use App\Metadata\DocTypeDefinition;
use App\Metadata\DocTypeRegistry;
use App\Metadata\FieldDefinition as Field;
use App\Metadata\MetadataSync;
use App\Models\DocType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class MetadataSyncTest extends MetadataTestCase
{
    public function test_core_doc_types_are_synced_when_a_tenant_is_provisioned(): void
    {
        $company = DocType::named('company');

        $this->assertSame('companies', $company->table_name);
        $this->assertSame(['name', 'abbreviation', 'column_break_1', 'default_currency_id', 'tax_id', 'taxes_enabled', 'contact_section', 'address', 'column_break_contact', 'phone', 'email', 'accounting_section', 'retained_earnings_account_id', 'stock_section', 'stock_valuation_method', 'allow_negative_stock', 'default_inventory_account_id', 'stock_adjustment_account_id', 'stock_surplus_account_id', 'default_cogs_account_id', 'opening_stock_account_id', 'selling_section', 'uses_delivery_notes', 'uses_purchase_receipts', 'default_receivable_account_id', 'default_payable_account_id', 'default_income_account_id', 'exchange_gain_account_id', 'exchange_loss_account_id', 'stock_received_not_billed_account_id', 'cheques_received_account_id', 'cheques_issued_account_id', 'visits_section', 'visit_distance', 'visit_required'], $company->fields->pluck('fieldname')->all());
        $this->assertSame(range(1, 35), $company->fields->pluck('position')->all());
        $this->assertTrue($company->field('name')->is_required);
        $this->assertTrue($company->field('name')->is_indexed);
    }

    public function test_syncing_again_changes_nothing(): void
    {
        $before = DocType::named('company')->fields->map->only(['id', 'fieldname', 'position', 'label'])->all();

        app(MetadataSync::class)->sync();

        $this->assertSame($before, DocType::named('company')->fields->map->only(['id', 'fieldname', 'position', 'label'])->all());
    }

    public function test_customer_changes_and_custom_fields_survive_a_sync(): void
    {
        $company = DocType::named('company');
        $manager = app(CustomFieldManager::class);

        $manager->update($company->field('tax_id'), ['label' => 'VAT number', 'is_required' => true]);
        $manager->add($company, ['label' => 'Region', 'fieldtype' => 'data', 'insert_after' => 'name']);
        $company->field('name')->update(['label' => ['en' => 'Company Name', 'ar' => 'اسم الشركة']]);

        app(MetadataSync::class)->sync();
        $company = DocType::named('company');

        $this->assertSame('VAT number', $company->field('tax_id')->displayLabel());
        $this->assertTrue($company->field('tax_id')->is_required);
        $this->assertSame('اسم الشركة', $company->field('name')->label['ar'], 'Human translations are kept');
        $this->assertSame(['name', 'custom_region', 'abbreviation', 'column_break_1', 'default_currency_id', 'tax_id', 'taxes_enabled', 'contact_section', 'address', 'column_break_contact', 'phone', 'email', 'accounting_section', 'retained_earnings_account_id', 'stock_section', 'stock_valuation_method', 'allow_negative_stock', 'default_inventory_account_id', 'stock_adjustment_account_id', 'stock_surplus_account_id', 'default_cogs_account_id', 'opening_stock_account_id', 'selling_section', 'uses_delivery_notes', 'uses_purchase_receipts', 'default_receivable_account_id', 'default_payable_account_id', 'default_income_account_id', 'exchange_gain_account_id', 'exchange_loss_account_id', 'stock_received_not_billed_account_id', 'cheques_received_account_id', 'cheques_issued_account_id', 'visits_section', 'visit_distance', 'visit_required'], $company->fields->pluck('fieldname')->all());
    }

    public function test_a_new_standard_field_lands_after_the_field_it_follows_in_code(): void
    {
        $company = DocType::named('company');
        app(CustomFieldManager::class)->reorder($company, ['tax_id', 'name', 'abbreviation', 'column_break_1', 'default_currency_id']);
        Schema::table('companies', fn (Blueprint $t) => $t->string('website')->nullable());

        $this->redefineCompany(fn (array $fields) => [...array_slice($fields, 0, 2), Field::data('website'), ...array_slice($fields, 2)]);
        app(MetadataSync::class)->sync();

        $this->assertSame(
            ['tax_id', 'name', 'abbreviation', 'website', 'column_break_1', 'default_currency_id', 'taxes_enabled', 'contact_section', 'address', 'column_break_contact', 'phone', 'email', 'accounting_section', 'retained_earnings_account_id', 'stock_section', 'stock_valuation_method', 'allow_negative_stock', 'default_inventory_account_id', 'stock_adjustment_account_id', 'stock_surplus_account_id', 'default_cogs_account_id', 'opening_stock_account_id', 'selling_section', 'uses_delivery_notes', 'uses_purchase_receipts', 'default_receivable_account_id', 'default_payable_account_id', 'default_income_account_id', 'exchange_gain_account_id', 'exchange_loss_account_id', 'stock_received_not_billed_account_id', 'cheques_received_account_id', 'cheques_issued_account_id', 'visits_section', 'visit_distance', 'visit_required'],
            DocType::named('company')->fields->pluck('fieldname')->all(),
        );
    }

    public function test_a_new_layout_reaches_companies_that_never_arranged_the_form(): void
    {
        $customer = DocType::named('customer');
        $fields = fn () => $customer->fields()->reorder('position')->where('is_archived', false)->pluck('fieldname')->all();
        $code = $fields();
        app(CustomFieldManager::class)->add($customer, ['label' => 'Shop size', 'fieldtype' => 'data', 'insert_after' => 'phone']);
        // As v1.0.22 left the companies that existed before it: the tabs added between the old order's fields.
        $scrambled = ['basic_tab', 'customer_name', 'phone', 'custom_shop_size', 'payment_tab', 'address', 'accounts_tab', 'default_price_list_id', 'contact_tab', 'is_enabled', 'accounts', 'status_tab', 'credit_limits', 'address_tab'];
        $arrange = function () use ($customer, $scrambled, $code) {
            foreach ([...$scrambled, ...array_diff($code, $scrambled)] as $i => $name) {
                $customer->fields()->where('fieldname', $name)->update(['position' => $i + 1]);
            }
        };

        $arrange();
        app(MetadataSync::class)->sync();
        $expected = $code;
        array_splice($expected, array_search('phone', $expected, true) + 1, 0, ['custom_shop_size']);
        $this->assertSame($expected, $fields(), 'The company\'s own field stays after the phone, in the Contact tab');

        // One the company arranged itself keeps its order.
        $arrange();
        $kept = $fields();
        $customer->fields()->where('fieldname', 'address')->update(['customized' => json_encode(['position'])]);
        app(MetadataSync::class)->sync();
        $this->assertSame($kept, $fields());
    }

    public function test_a_standard_field_removed_from_code_is_archived_not_dropped(): void
    {
        $this->redefineCompany(fn (array $fields) => array_values(array_filter($fields, fn (Field $f) => $f->fieldname !== 'tax_id')));
        app(MetadataSync::class)->sync();

        $this->assertTrue(DocType::named('company')->field('tax_id')->is_archived);
        $this->assertTrue(Schema::hasColumn('companies', 'tax_id'));
    }

    public function test_a_field_without_a_column_is_reported_to_the_developer(): void
    {
        $this->redefineCompany(fn (array $fields) => [...$fields, Field::data('missing_column')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Field "company.missing_column" has no column in table "companies"');

        app(MetadataSync::class)->sync();
    }

    public function test_a_filterable_field_without_an_index_is_reported_to_the_developer(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->string('city')->nullable());
        $this->redefineCompany(fn (array $fields) => [...$fields, Field::data('city')->inFilter()]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('so it must be indexed');

        app(MetadataSync::class)->sync();
    }

    /** @param callable(list<Field>): list<Field> $change */
    private function redefineCompany(callable $change): void
    {
        $registry = app(DocTypeRegistry::class);
        $original = $registry->all()['company'];

        $registry->register('company', fn () => DocTypeDefinition::make('company', 'companies')
            ->module('setup')->label('Company')->titleField('name')
            ->fields($change($original->getFields())));
    }
}

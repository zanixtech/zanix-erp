<?php

namespace Tests\Feature\Metadata;

use App\Metadata\CustomFieldManager;
use App\Models\DocType;
use App\Models\Document;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CustomFieldTest extends MetadataTestCase
{
    private CustomFieldManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = app(CustomFieldManager::class);
    }

    public function test_a_custom_field_is_a_real_indexed_column(): void
    {
        $field = $this->manager->add(DocType::named('company'), [
            'label' => 'Branch count', 'fieldtype' => 'int', 'in_filter' => true, 'in_list_view' => true,
        ]);

        $this->assertSame('custom_branch_count', $field->fieldname);
        $this->assertTrue($field->is_custom);
        $this->assertSame('int8', Schema::getColumnType('companies', 'custom_branch_count'));
        $this->assertTrue(collect(Schema::getIndexes('companies'))->contains(fn ($i) => $i['columns'] === ['custom_branch_count']));

        $companies = Document::for(DocType::named('company'));
        $companies->newQuery()->whereKey($this->company->id)->update(['custom_branch_count' => 7]);
        $this->assertSame(7, $companies->newQuery()->where('custom_branch_count', 7)->sole()->custom_branch_count);
    }

    public function test_money_fields_store_exactly_three_decimals(): void
    {
        $this->manager->add(DocType::named('company'), ['label' => 'Capital', 'fieldtype' => 'currency']);

        $column = collect(Schema::getColumns('companies'))->firstWhere('name', 'custom_capital');
        $this->assertSame('numeric(21,3)', $column['type']);
    }

    public function test_custom_fields_get_unique_names_and_land_where_asked(): void
    {
        $company = DocType::named('company');
        $this->manager->add($company, ['label' => 'Region', 'fieldtype' => 'data']);
        $second = $this->manager->add($company, ['label' => 'Region', 'fieldtype' => 'data', 'insert_after' => 'name']);

        $this->assertSame('custom_region_2', $second->fieldname);
        $this->assertSame(['name', 'custom_region_2'], array_slice(DocType::named('company')->fields->pluck('fieldname')->all(), 0, 2));
    }

    public function test_choice_and_link_fields_need_their_options(): void
    {
        $company = DocType::named('company');

        $this->assertValidationError(fn () => $this->manager->add($company, ['label' => 'Size', 'fieldtype' => 'select', 'options' => ' ']),
            'options', 'A choice list needs at least one option. Enter one option per line, for example "Cash" and "Card".');
        $this->assertValidationError(fn () => $this->manager->add($company, ['label' => 'Parent', 'fieldtype' => 'link', 'options' => 'nothing']),
            'options', 'Choose which kind of record this field links to (for example Company).');

        $link = $this->manager->add($company, ['label' => 'Parent company', 'fieldtype' => 'link', 'options' => 'company']);
        $this->assertTrue($link->is_indexed, 'Links are always indexed');
    }

    public function test_removing_a_custom_field_keeps_its_column_and_data(): void
    {
        $field = $this->manager->add(DocType::named('company'), ['label' => 'Region', 'fieldtype' => 'data']);
        Document::for(DocType::named('company'))->newQuery()->update(['custom_region' => 'Erbil']);

        $this->manager->archive($field);

        $this->assertTrue($field->fresh()->is_archived);
        $this->assertFalse(DocType::named('company')->dataFields()->contains('fieldname', 'custom_region'));
        $this->assertSame('Erbil', Document::for(DocType::named('company'))->newQuery()->value('custom_region'));

        $this->manager->restore($field->fresh());
        $this->assertTrue(DocType::named('company')->dataFields()->contains('fieldname', 'custom_region'));
    }

    public function test_standard_fields_can_only_be_customised_within_limits(): void
    {
        $company = DocType::named('company');

        $this->assertValidationError(fn () => $this->manager->update($company->field('name'), ['options' => 'x']), 'options');
        $this->assertValidationError(fn () => $this->manager->update($company->field('name'), ['is_required' => false]),
            'is_required', 'Company Name is required by Zanix, so it cannot be made optional.');
        $this->assertValidationError(fn () => $this->manager->update($company->field('name'), ['is_hidden' => true]),
            'is_hidden', 'Company Name is required, so it cannot be hidden. Make it optional first, or keep it visible.');
        $this->assertValidationError(fn () => $this->manager->archive($company->field('tax_id')), 'fieldname');

        $field = $this->manager->update($company->field('tax_id'), ['is_required' => true, 'label' => 'Tax ID']);
        $this->assertSame(['is_required'], $field->customized, 'Unchanged properties are not marked as customised');

        $this->manager->update($field, ['is_required' => false]);
        $this->assertFalse($field->fresh()->is_required, 'A field the customer made required can be made optional again');
    }

    public function test_reordering_remembers_the_customer_order(): void
    {
        $company = DocType::named('company');
        $this->manager->reorder($company, ['tax_id', 'name', 'abbreviation', 'column_break_1', 'default_currency_id']);

        $company = DocType::named('company');
        $this->assertSame('tax_id', $company->fields->first()->fieldname);
        $this->assertContains('position', $company->field('tax_id')->customized);
    }

    private function assertValidationError(callable $call, string $key, ?string $message = null): void
    {
        try {
            $call();
            $this->fail("Expected a validation error on {$key}.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
            if ($message) {
                $this->assertSame($message, $e->errors()[$key][0]);
            }
        }
    }
}

<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Inventory\ItemVariants;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Navigation\Screens;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/**
 * The simpler variants (Aga, 2026-12-22): choose the item's attributes, then one row per variant with its name,
 * values (several where the attribute allows it), barcode and prices; and an Items module in the sidebar.
 */
class ItemVariantsPageTest extends MetadataTestCase
{
    private DocumentService $documents;

    private ItemVariants $variants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);
        $this->variants = app(ItemVariants::class);
    }

    public function test_plans_with_their_own_values_several_modules_and_prices_on_two_price_lists(): void
    {
        $users = $this->attribute('Users', ['2', '10', '15']);
        $storage = $this->attribute('Storage', ['1 GB', '10 GB']);
        $modules = $this->attribute('Modules', ['Accounting', 'Stock', 'Selling', 'Buying', 'POS', 'CRM'], several: true);
        $erp = $this->item('ZANIX-ERP', 'Zanix ERP');
        $selling = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $resale = $this->documents->create(DocType::named('price_list'), ['price_list_name' => 'Resellers', 'currency_id' => $this->company->default_currency_id, 'selling' => true], $this->admin)->id;

        $made = $this->variants->save($erp, [$users, $storage, $modules], [
            ['name' => 'Starter', 'values' => [$users => ['2'], $storage => ['1 GB'], $modules => ['Selling', 'Accounting', 'Buying', 'Stock']], 'barcode' => '6260000000017',
                'prices' => [['price_list_id' => $selling, 'rate' => '150']]],
            ['name' => 'Business', 'values' => [$users => '10', $storage => '10 GB', $modules => ['Accounting', 'Stock', 'Selling', 'Buying', 'POS']],
                'prices' => [['price_list_id' => $selling, 'rate' => '400'], ['price_list_id' => $resale, 'rate' => '350']]],
            ['name' => 'Enterprise', 'values' => [$users => ['15'], $storage => ['10 GB'], $modules => ['Accounting', 'Stock', 'Selling', 'Buying', 'POS', 'CRM']]],
        ], $this->admin);

        $this->assertSame(3, $made);
        $erp->refresh();
        $this->assertTrue((bool) $erp->has_variants);
        $plans = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $erp->id)->orderBy('id')->get();
        $this->assertSame(['ZANIX-ERP-STARTER', 'ZANIX-ERP-BUSINESS', 'ZANIX-ERP-ENTERPRISE'], $plans->pluck('name')->all());
        $this->assertSame(['Zanix ERP (Starter)', 'Zanix ERP (Business)', 'Zanix ERP (Enterprise)'], $plans->pluck('item_name')->all());
        // Several values, kept in the attribute's own order whatever order they were ticked in.
        $this->assertSame(['2', '1 GB', 'Accounting, Stock, Selling, Buying'], $this->values($plans[0]->id, [$users, $storage, $modules]));
        $this->assertSame('6260000000017', DB::table('item_barcodes')->where(['parent_type' => 'item', 'parent_id' => $plans[0]->id])->value('barcode'));
        $this->assertSame([['Standard Selling', '400.000'], ['Resellers', '350.000']], DB::table('item_prices as p')->join('price_lists as l', 'l.id', '=', 'p.price_list_id')
            ->where('p.item_id', $plans[1]->id)->orderBy('p.id')->get()->map(fn ($p) => [$p->price_list_name, (string) $p->price_list_rate])->all());

        // The page shows them, with their values and prices.
        $page = $this->variants->page($erp);
        $this->assertSame([$users, $storage, $modules], $page['chosen']);
        $this->assertSame([$users, $storage, $modules], $page['used']);
        $this->assertSame([['list' => 'Resellers', 'unit' => null, 'rate' => '350'], ['list' => 'Standard Selling', 'unit' => null, 'rate' => '400']], array_map(fn ($p) => array_diff_key($p, ['id' => 1, 'from' => 1]), $page['variants'][1]['prices']), 'By price list name');
    }

    public function test_values_typed_on_the_items_own_attributes_table_dont_hide_any_value(): void
    {
        // As on production: the item's Attributes table had "15" and "enterprise" typed in, matching no value.
        $users = $this->attribute('Users', ['Two', 'Ten', 'Fifteen'], several: true);
        $modules = $this->attribute('Modules', ['Accounting · Stock', 'Accounting · Stock · POS']);
        $erp = $this->documents->create(DocType::named('item'), ['name' => '1', 'item_name' => 'Zanix ERP', 'is_stock_item' => false, 'has_variants' => true,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'attributes' => [['attribute_id' => $users, 'attribute_value' => '15'], ['attribute_id' => $modules, 'attribute_value' => 'enterprise']]], $this->admin);

        $page = $this->variants->page($erp);
        $this->assertArrayNotHasKey('limits', $page, 'Every value is offered');
        $this->assertSame(['Two', 'Ten', 'Fifteen'], array_column(collect($page['attributes'])->firstWhere('id', $users)['values'], 'value'));

        $this->variants->save($erp, [$users, $modules], [['name' => 'Starter', 'values' => [$users => ['Two'], $modules => ['Accounting · Stock']]]], $this->admin);
        $this->assertSame(['Two', 'Accounting · Stock'], $this->values((int) DB::table('items')->where('name', '1-STARTER')->value('id'), [$users, $modules]));
        $this->assertSame([null, null], DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $erp->id])->orderBy('idx')->pluck('attribute_value')->all(), 'The old typed values are cleared');
    }

    public function test_a_variant_without_a_name_is_named_and_coded_after_its_values(): void
    {
        $colour = $this->attribute('Colour', [['Red', 'RED'], ['Blue', null]]);
        $size = $this->attribute('Size', [['Small', 'S'], ['Large', 'L']]);
        $shirt = $this->item('SHIRT', 'Shirt');

        $this->variants->save($shirt, [$colour, $size], [
            ['values' => [$colour => ['Red'], $size => ['Large']]],
            ['values' => [$colour => ['blue'], $size => ['Small']]], // another case: the attribute's spelling is kept
            ['name' => '', 'values' => [], 'barcode' => ''], // an empty row is left out
        ], $this->admin);

        $made = Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $shirt->id)->orderBy('id')->get();
        $this->assertSame(['SHIRT-RED-L', 'SHIRT-BLUE-S'], $made->pluck('name')->all(), 'Short codes where they exist, else the value');
        $this->assertSame(['Shirt (Red / Large)', 'Shirt (Blue / Small)'], $made->pluck('item_name')->all());
        $this->assertSame(['Blue', 'Small'], $this->values($made[1]->id, [$colour, $size]));
    }

    public function test_mistakes_are_shown_on_their_rows_and_nothing_is_saved(): void
    {
        $users = $this->attribute('Users', ['2', '10']);
        $modules = $this->attribute('Modules', ['Accounting', 'Stock', 'POS'], several: true);
        $erp = $this->item('ZANIX-ERP', 'Zanix ERP');
        $this->variants->save($erp, [$users, $modules], [['name' => 'Starter', 'values' => [$users => ['2'], $modules => ['Accounting', 'Stock']], 'barcode' => '111']], $this->admin);
        $before = DB::table('items')->count();

        $errors = $this->refused(fn () => $this->variants->save($erp, [$users, $modules], [
            ['name' => 'Again', 'values' => [$users => ['2'], $modules => ['Stock', 'Accounting']]], // the same values, in another order
            ['name' => 'Missing', 'values' => [$users => ['10']]],
            ['name' => 'Odd', 'values' => [$users => ['99'], $modules => ['POS']]],
            ['name' => 'Scanned', 'values' => [$users => ['10'], $modules => ['POS']], 'barcode' => '111'],
            ['name' => 'Starter', 'values' => [$users => ['10'], $modules => ['Accounting', 'POS']]], // its code is Starter's
            ['name' => 'Priced', 'values' => [$users => ['10'], $modules => ['Stock']], 'prices' => [['price_list_id' => DB::table('price_lists')->value('id'), 'rate' => '-5']]],
        ], $this->admin));

        $this->assertStringContainsString('already has these values', $errors['rows.0.values'][0]);
        $this->assertStringContainsString('needs one value for each', $errors['rows.1.values'][0]);
        $this->assertStringContainsString('"99" isn\'t a value of Users', $errors['rows.2.values'][0]);
        $this->assertStringStartsWith('barcode 111 belongs to item ZANIX-ERP-STARTER', $errors['rows.3.barcode'][0], 'Without the item\'s own "Row 1:"');
        $this->assertArrayHasKey('rows.4.name', $errors);
        $this->assertStringContainsString('can\'t be negative', $errors['rows.5.prices.0'][0]);
        $this->assertSame($before, DB::table('items')->count(), 'All or nothing');
    }

    public function test_attributes_that_allow_several_values(): void
    {
        $modules = $this->attribute('Modules', ['Accounting', 'POS'], several: true);
        $users = $this->attribute('Users', ['2', '10']);
        $erp = $this->item('ZANIX-ERP', 'Zanix ERP');

        // An attribute with one value each keeps only one.
        $this->variants->save($erp, [$users, $modules], [['name' => 'Starter', 'values' => [$users => ['2', '10'], $modules => ['Accounting', 'POS']]]], $this->admin);
        $starter = DB::table('items')->where('name', 'ZANIX-ERP-STARTER')->value('id');
        $this->assertSame(['2', 'Accounting, POS'], $this->values($starter, [$users, $modules]));

        // Its values can't hold a comma, and it can't go back to one value while variants have several.
        $attribute = Document::for(DocType::named('item_attribute'))->newQuery()->findOrFail($modules);
        $this->assertStringContainsString('can\'t contain a comma', implode(' ', $this->refused(fn () => $this->documents->update($attribute, ['values' => [
            ['attribute_value' => 'Accounting'], ['attribute_value' => 'POS'], ['attribute_value' => 'HR, Payroll']]], $this->admin))['values.2.attribute_value']));
        $this->assertArrayHasKey('allows_several', $this->refused(fn () => $this->documents->update($attribute, ['allows_several' => false], $this->admin)));
        // A short code is optional now.
        $this->documents->update($attribute, ['values' => [['attribute_value' => 'Accounting'], ['attribute_value' => 'POS'], ['attribute_value' => 'HR']]], $this->admin);
        $this->assertNull(DB::table('item_attribute_values')->where(['parent_id' => $modules, 'attribute_value' => 'HR'])->value('abbreviation'));
    }

    public function test_an_item_with_stock_cant_have_variants(): void
    {
        $users = $this->attribute('Users', ['2']);
        $box = $this->item('BOX', 'Box', ['is_stock_item' => true]);
        $warehouse = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $box->id, 'qty' => '1', 'basic_rate' => '10', 't_warehouse_id' => $warehouse]]], $this->admin), $this->admin);

        $errors = $this->refused(fn () => $this->variants->save($box, [$users], [['name' => 'One', 'values' => [$users => ['2']]]], $this->admin));
        $this->assertStringContainsString('already has stock movements', $errors['attributes'][0]);
        $this->assertStringContainsString('at least one attribute', $this->refused(fn () => $this->variants->save($box, [], [], $this->admin))['attributes'][0]);
    }

    public function test_the_page_the_button_and_the_items_module(): void
    {
        $this->withoutVite(); // CI's test job doesn't build the front end
        $this->actingAs($this->admin);
        $users = $this->attribute('Users', ['2', '10']);
        $erp = $this->item('ZANIX-ERP', 'Zanix ERP');

        // "Create variants" on the item opens its variants page.
        $this->post('http://acme.zanix.test/next/d/item/'.$erp->id.'/actions/createVariants')->assertRedirect('/next/items/'.$erp->id.'/variants');
        $props = $this->get('http://acme.zanix.test/next/items/'.$erp->id.'/variants')->assertOk()->viewData('page')['props'];
        $this->assertSame('Items/Variants', $this->get('http://acme.zanix.test/next/items/'.$erp->id.'/variants')->viewData('page')['component']);
        $this->assertSame('ZANIX-ERP', $props['item']['code']);
        $this->assertContains('Users', array_column($props['attributes'], 'name'));

        $this->post('http://acme.zanix.test/next/items/'.$erp->id.'/variants', ['attributes' => [$users], 'rows' => [
            ['name' => 'Starter', 'values' => [$users => ['2']], 'prices' => [['price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'rate' => '150']]],
        ]])->assertRedirect('/next/items/'.$erp->id.'/variants')->assertSessionHasNoErrors();
        $this->assertTrue(DB::table('items')->where('name', 'ZANIX-ERP-STARTER')->exists());
        $this->post('http://acme.zanix.test/next/items/'.$erp->id.'/variants', ['attributes' => [$users], 'rows' => [['name' => 'Again', 'values' => [$users => ['2']]]]])
            ->assertSessionHasErrors('rows.0.values');
        // A variant has no variants page of its own.
        $this->get('http://acme.zanix.test/next/items/'.DB::table('items')->where('name', 'ZANIX-ERP-STARTER')->value('id').'/variants')->assertNotFound();

        // Everything about items in one module in the sidebar; plans and permissions still go by the doc type's own module.
        $modules = Screens::byModule($this->admin);
        $items = array_map(fn ($s) => $s->key, $modules['items']);
        $this->assertSame(['doctype:item', 'doctype:item_price', 'doctype:price_list', 'doctype:pricing_rule', 'doctype:product_bundle', 'doctype:item_group', 'doctype:item_attribute', 'doctype:brand', 'doctype:uom'], $items);
        foreach (['stock', 'selling'] as $module) {
            $this->assertEmpty(array_intersect($items, array_map(fn ($s) => $s->key, $modules[$module] ?? [])));
        }
        $this->assertSame('stock', DocType::named('item')->module);
        $this->assertSame(array_keys($modules)[array_search('stock', array_keys($modules), true) + 1], 'items', 'Right after Stock');
    }

    private function attribute(string $name, array $values, bool $several = false): int
    {
        return $this->documents->create(DocType::named('item_attribute'), ['attribute_name' => $name, 'allows_several' => $several,
            'values' => array_map(fn ($v) => is_array($v) ? ['attribute_value' => $v[0], 'abbreviation' => $v[1]] : ['attribute_value' => $v], $values)], $this->admin)->id;
    }

    private function item(string $code, string $name, array $extra = []): Document
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name, 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin);
    }

    /** @return list<string> the variant's value of each attribute, in this order */
    private function values(int $variant, array $attributes): array
    {
        $values = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $variant])->pluck('attribute_value', 'attribute_id');

        return array_map(fn ($id) => (string) $values[$id], $attributes);
    }

    /** @return array<string, list<string>> */
    private function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Zanix saved it.');
    }
}

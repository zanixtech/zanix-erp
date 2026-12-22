<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Controllers\ItemController;
use App\Inventory\InventoryDocTypes as T;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Reports\Stock\StockBalanceReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class VariantsBundlesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $colour;

    private int $size;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->colour = $this->attribute('Colour', [['Red', 'RED'], ['Blue', 'BLU']]);
        $this->size = $this->attribute('Size', [['Small', 'S'], ['Large', 'L']]);
    }

    public function test_a_template_generates_every_combination_once(): void
    {
        $shirt = $this->template('SHIRT', 'Shirt', [[$this->colour, null], [$this->size, null]]);

        $made = app(ItemController::class)->createVariants($shirt, $this->admin);

        $this->assertSame(['SHIRT-RED-S', 'SHIRT-RED-L', 'SHIRT-BLU-S', 'SHIRT-BLU-L'], array_map(fn ($d) => $d->name, $made));
        $this->assertSame('Shirt (Blue / Large)', $made[3]->item_name);
        $this->assertSame($shirt->id, (int) $made[0]->variant_of_id);
        $this->assertSame((int) $shirt->stock_uom_id, (int) $made[0]->stock_uom_id);
        $this->assertSame([], app(ItemController::class)->createVariants($shirt, $this->admin), 'Nothing twice');
    }

    public function test_a_template_can_use_only_some_values(): void
    {
        $shirt = $this->template('TEE', 'T-shirt', [[$this->colour, 'Red'], [$this->size, 'small, LARGE']]);

        $this->assertSame(['TEE-RED-S', 'TEE-RED-L'], array_map(fn ($d) => $d->name, app(ItemController::class)->createVariants($shirt, $this->admin)));
    }

    public function test_variants_hold_stock_and_add_up_by_template(): void
    {
        $shirt = $this->template('SHIRT', 'Shirt', [[$this->colour, null], [$this->size, 'Large']]);
        [$red, $blue] = app(ItemController::class)->createVariants($shirt, $this->admin);
        $main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');

        $this->assertRefused(fn () => $this->receive($shirt->id, $main, '1'), 'Row 1: Shirt is a template; choose one of its variants.');
        $this->receive($red->id, $main, '4');
        $this->receive($blue->id, $main, '6');

        $each = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => now()->toDateString()], $this->admin);
        $this->assertCount(2, $each->rows);
        $summed = app(StockBalanceReport::class)->run(['company_id' => $this->company->id, 'to_date' => now()->toDateString(), 'by_template' => true], $this->admin);
        $this->assertSame([['SHIRT · Shirt', '10', '10000.000']], array_map(fn ($r) => [$r['item'], $r['qty'], $r['value']], $summed->rows));
    }

    public function test_variants_need_valid_unique_values(): void
    {
        $shirt = $this->template('SHIRT', 'Shirt', [[$this->colour, null], [$this->size, null]]);
        app(ItemController::class)->createVariants($shirt, $this->admin);

        $this->assertRefused(fn () => $this->variant($shirt, [[$this->colour, 'Red']]), 'A variant needs one value for each of the template\'s attributes (Colour, Size).');
        $this->assertRefused(fn () => $this->variant($shirt, [[$this->colour, 'Green'], [$this->size, 'Small']]), '"Green" isn\'t a value of Colour.');
        $this->assertRefused(fn () => $this->variant($shirt, [[$this->colour, 'red'], [$this->size, 'small']]), 'Variant SHIRT-RED-S already has these values.');

        $this->assertRefused(fn () => $this->documents->update(DocType::named('item_attribute')->newDocumentQuery()->find($this->colour), ['values' => [['attribute_value' => 'Blue', 'abbreviation' => 'BLU']]], $this->admin),
            'Variants use the value "Red", so it can\'t be removed.');
    }

    public function test_the_create_variants_button(): void
    {
        $shirt = $this->template('SHIRT', 'Shirt', [[$this->size, null]]);

        // It opens the item's variants page (ItemVariantsPageTest), where the variants are made.
        $this->withoutVite();
        $this->post('http://acme.zanix.test/next/d/item/'.$shirt->id.'/actions/createVariants')
            ->assertRedirect('/next/items/'.$shirt->id.'/variants')->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('items')->where('variant_of_id', $shirt->id)->count());
    }

    public function test_a_bundle_has_no_stock_and_holds_stock_items(): void
    {
        $tv = $this->item('TV', 'Television');
        $stand = $this->item('STAND', 'TV stand');
        $set = $this->item('TV-SET', 'TV with stand', ['is_stock_item' => false]);

        $bundle = $this->documents->create(DocType::named('product_bundle'), ['item_id' => $set, 'items' => [['item_id' => $tv, 'qty' => '1'], ['item_id' => $stand, 'qty' => '1']]], $this->admin);
        $this->assertSame('TV with stand', $bundle->bundle_name);

        $this->assertRefused(fn () => $this->documents->create(DocType::named('product_bundle'), ['item_id' => $tv, 'items' => [['item_id' => $stand, 'qty' => '1']]], $this->admin),
            'The bundle item must be an item with "Keep Stock" off');
        $other = $this->item('TV-SET2', 'TV deal', ['is_stock_item' => false]);
        $this->assertRefused(fn () => $this->documents->create(DocType::named('product_bundle'), ['item_id' => $other, 'items' => [['item_id' => $set, 'qty' => '1'], ['item_id' => $tv, 'qty' => '0']]], $this->admin),
            'Row 1: choose an item that keeps stock (not a template or another bundle).');
    }

    private function attribute(string $name, array $values): int
    {
        return $this->documents->create(DocType::named('item_attribute'), ['attribute_name' => $name,
            'values' => array_map(fn ($v) => ['attribute_value' => $v[0], 'abbreviation' => $v[1]], $values)], $this->admin)->id;
    }

    private function template(string $code, string $name, array $attributes): Document
    {
        return $this->documents->create(DocType::named('item'), $this->base($code, $name) + ['has_variants' => true,
            'attributes' => array_map(fn ($a) => ['attribute_id' => $a[0], 'attribute_value' => $a[1]], $attributes)], $this->admin);
    }

    private function variant(Document $template, array $values): Document
    {
        return $this->documents->create(DocType::named('item'), $this->base('V-'.uniqid(), 'Variant') + ['variant_of_id' => $template->id,
            'attributes' => array_map(fn ($a) => ['attribute_id' => $a[0], 'attribute_value' => $a[1]], $values)], $this->admin);
    }

    private function item(string $code, string $name, array $extra = []): int
    {
        return $this->documents->create(DocType::named('item'), $extra + $this->base($code, $name), $this->admin)->id;
    }

    private function base(string $code, string $name): array
    {
        return ['name' => $code, 'item_name' => $name, 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'),
            'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')];
    }

    private function receive(int $item, int $warehouse, string $qty): void
    {
        $this->documents->submit($this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $item, 'qty' => $qty, 'basic_rate' => '1000', 't_warehouse_id' => $warehouse]]], $this->admin), $this->admin);
    }

    private function assertRefused(callable $call, string $contains): void
    {
        try {
            $call();
            $this->fail('Expected a refusal: '.$contains);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($contains, collect($e->errors())->flatten()->implode(' | '));
        }
    }
}

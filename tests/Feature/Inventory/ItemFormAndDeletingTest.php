<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Inventory\ItemVariants;
use App\Metadata\DocumentService;
use App\Metadata\MetadataSync;
use App\Models\DocType;
use App\Models\Document;
use App\Pos\PosCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/**
 * The item form asks one question about variants, and items can be deleted with their prices and
 * variants when nothing uses them (Aga, 2026-12-27).
 */
class ItemFormAndDeletingTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    private DocumentService $documents;

    private int $size;

    private int $modules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->documents = app(DocumentService::class);
        $this->size = $this->attribute('Size', ['S', 'L', 'XL']);
        $this->modules = $this->attribute('Modules', ['Stock', 'POS', 'CRM'], several: true);
    }

    public function test_the_form_asks_one_question_about_variants(): void
    {
        $props = $this->get(self::HOST.'/next/d/item/new')->assertOk()->viewData('page')['props'];
        $fields = collect($props['layout'])->flatMap(fn ($t) => $t['sections'])->flatMap(fn ($s) => $s['columns'])->flatten(1)->keyBy('name');

        $this->assertSame(['choice', 'Variants'], [$fields['has_variants']['type'], $fields['has_variants']['label']]);
        $this->assertSame(['none', 'template', 'variant'], array_column($fields['has_variants']['choices'], 'value'));
        $this->assertSame(['variant_of_id', 'attributes'], $fields['has_variants']['choices'][2]['shows']);
        $this->assertSame(['field' => 'variant_of_id', 'action' => 'fromTemplate'], $fields['attributes']['filledBy']);
        $this->assertArrayNotHasKey('actions', $fields['attributes']);
    }

    public function test_existing_companies_get_the_question_in_its_own_part_of_the_form(): void
    {
        // As a company made before this release has it.
        $item = DocType::named('item');
        $fields = fn () => DB::table('doc_fields')->where('doc_type_id', $item->id);
        $old = function () use ($fields) {
            $fields()->whereIn('fieldname', ['variants_section', 'column_break_2'])->delete();
            $names = $fields()->whereNotIn('fieldname', ['has_variants', 'variant_of_id'])->orderBy('position')->pluck('fieldname')->all();
            array_splice($names, array_search('valuation_method', $names, true) + 1, 0, ['has_variants', 'variant_of_id']);
            foreach ($names as $i => $name) {
                $fields()->where('fieldname', $name)->update(['position' => $i + 1]);
            }
        };
        $update = function () {
            (require database_path('migrations/tenant/2026_12_31_000002_move_item_variant_fields.php'))->up();
            app(MetadataSync::class)->sync();
        };
        $order = fn () => $fields()->orderBy('position')->pluck('fieldname')->all();

        $old();
        $update();
        $this->assertSame(['is_enabled', 'variants_section', 'has_variants', 'column_break_2', 'variant_of_id', 'attributes_section', 'attributes'],
            array_slice($order(), array_search('is_enabled', $order(), true), 7));

        // A company that arranged the form itself keeps its order.
        $old();
        $fields()->where('fieldname', 'brand_id')->update(['customized' => json_encode(['position'])]);
        $update();
        $this->assertSame('has_variants', $order()[array_search('valuation_method', $order(), true) + 1]);
    }

    public function test_the_item_page_has_tabs_with_the_other_units_under_the_stock_unit(): void
    {
        $layout = $this->get(self::HOST.'/next/d/item/new')->assertOk()->viewData('page')['props']['layout'];

        $this->assertSame(['Details', 'Barcodes', 'Defaults', 'Taxes'], array_column($layout, 'label'));
        $names = fn (array $tab) => collect($tab['sections'])->flatMap(fn ($s) => $s['columns'])->flatten(1)->pluck('name')->all();
        $this->assertSame([['barcodes'], ['item_defaults'], ['taxes']], array_map($names, array_slice($layout, 1)));
        $first = collect($layout[0]['sections'][0]['columns'][0]);
        $this->assertSame(['stock_uom_id', 'uoms'], $first->pluck('name')->slice(-2)->values()->all());
        $this->assertTrue($first->last()['inline']);
    }

    public function test_a_new_item_with_variants_opens_its_variants_page(): void
    {
        $values = ['name' => 'TEE', 'item_name' => 'T-shirt', 'has_variants' => true, 'attributes' => []] + $this->base();
        $response = $this->post(self::HOST.'/next/d/item', ['values' => $values])->assertSessionHasNoErrors();
        $tee = DB::table('items')->where('name', 'TEE')->first();
        $response->assertRedirect("/next/items/{$tee->id}/variants");
        $this->assertTrue($tee->has_variants);

        // It has no attributes yet, so nothing can be a variant of it.
        $errors = $this->refused(fn () => $this->item('TEE-X', 'T-shirt X', ['variant_of_id' => $tee->id]));
        $this->assertStringContainsString('has no attributes yet', $errors['variant_of_id'][0]);

        // A normal item opens itself.
        $this->post(self::HOST.'/next/d/item', ['values' => ['name' => 'CUP', 'item_name' => 'Cup'] + $this->base()])
            ->assertRedirect('/next/d/item/'.DB::table('items')->where('name', 'CUP')->value('id'));
    }

    public function test_choosing_the_main_item_lists_its_attributes_and_their_values(): void
    {
        [$tee] = $this->shirts(['S']);
        $answer = $this->postJson(self::HOST.'/next/d/item/tables/attributes/fromTemplate', ['values' => ['variant_of_id' => $tee->id, 'attributes' => [['attribute_id' => $this->size, 'attribute_value' => 'L']]]])->assertOk();
        $this->assertSame([[$this->size, 'L']], array_map(fn ($r) => [$r['attribute_id'], $r['attribute_value']], $answer->json('values.attributes')), 'A value already chosen is kept');
        $this->assertSame('Size', $answer->json("labels.attributes\\.attribute_id.{$this->size}") ?? $answer->json('labels')['attributes.attribute_id'][$this->size]);

        $options = fn (int $attribute, ?string $value = null) => $this->getJson(self::HOST.'/next/d/item/links/attribute_value?'.http_build_query(['q' => '', 'table' => 'attributes', 'row' => ['attribute_id' => $attribute, 'attribute_value' => $value]]))->assertOk()->json('options');
        $this->assertSame(['S', 'L', 'XL'], array_column($options($this->size), 'value'));
        // Several values: each choice adds one, or takes it off, in the attribute's order.
        $this->assertSame([['Stock, CRM', 'Add Stock'], ['POS, CRM', 'Add POS'], ['', 'Remove CRM']], array_map(fn ($o) => [$o['value'], $o['label']], $options($this->modules, 'CRM')));
    }

    public function test_a_variant_gets_an_attribute_its_main_item_got_later(): void
    {
        [$tee, $small] = $this->shirts(['S']);
        app(ItemVariants::class)->save($tee, [$this->size, $this->modules], [], $this->admin);
        $row = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $small->id])->first();
        $rows = $this->postJson(self::HOST.'/next/d/item/tables/attributes/fromTemplate', ['values' => ['variant_of_id' => $tee->id,
            'attributes' => [['id' => $row->id, 'attribute_id' => $this->size, 'attribute_value' => 'S']]]])->assertOk()->json('values.attributes');
        $this->assertSame([[$row->id, 'S'], [null, null]], array_map(fn ($r) => [$r['id'], $r['attribute_value']], $rows), 'Its own row, and an empty one for the new attribute');

        $rows[1]['attribute_value'] = 'Stock, POS';
        $this->put(self::HOST.'/next/d/item/'.$small->id, ['values' => ['attributes' => $rows]])->assertSessionHasNoErrors();
        $this->assertSame(['S', 'Stock, POS'], DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $small->id])->orderBy('idx')->pluck('attribute_value')->all());
    }

    public function test_an_item_with_variants_stays_one(): void
    {
        [$tee] = $this->shirts(['S', 'L']);
        $errors = $this->refused(fn () => $this->documents->update($tee, ['has_variants' => false, 'attributes' => []], $this->admin));
        $this->assertStringContainsString('has 2 variants', $errors['has_variants'][0]);
    }

    public function test_an_item_is_deleted_with_its_prices(): void
    {
        $cup = $this->item('CUP', 'Cup');
        $this->price($cup->id);
        $this->delete(self::HOST.'/next/d/item/'.$cup->id)->assertRedirect('/next/d/item');

        $this->assertFalse(DB::table('items')->where('id', $cup->id)->exists());
        $this->assertSame(0, DB::table('item_prices')->where('item_id', $cup->id)->count());
        $deleted = DB::table('document_activities as a')->join('doc_types as t', 't.id', '=', 'a.doc_type_id')->where('a.action', 'deleted')->orderBy('a.id')->pluck('t.name')->all();
        $this->assertSame(['item_price', 'item'], $deleted, 'Both are in the activity log');
    }

    public function test_an_item_is_deleted_with_all_its_variants_or_none(): void
    {
        [$tee, $small, $large] = $this->shirts(['S', 'L']);
        $this->price($small->id);
        $step = fn () => $this->get(self::HOST.'/next/d/item/'.$tee->id)->assertOk()->viewData('page')['props']['steps']['delete'];
        $this->assertSame('Delete T-shirt and its 2 variants?', $step()['confirm']);

        // A draft on one variant keeps them all, and the question says so.
        $entry = $this->receipt($large->id);
        $this->assertSame(['T-shirt can\'t be deleted', 'disable', true], [$step()['confirm'], $step()['action'], $step()['blocked']]);
        $this->assertStringContainsString('TEE-L: Stock Entry (1)', $step()['detail']);
        $this->delete(self::HOST.'/next/d/item/'.$tee->id);
        $this->assertSame(3, DB::table('items')->whereIn('id', [$tee->id, $small->id, $large->id])->count(), 'All or nothing');
        $this->assertSame(1, DB::table('item_prices')->where('item_id', $small->id)->count());

        // Without that draft they all go.
        $this->documents->delete($entry, $this->admin);
        $this->delete(self::HOST.'/next/d/item/'.$tee->id)->assertRedirect('/next/d/item');
        $this->assertSame(0, DB::table('items')->whereIn('id', [$tee->id, $small->id, $large->id])->count());
    }

    public function test_a_used_item_is_kept_and_can_be_disabled_instead(): void
    {
        [$tee, $small, $large] = $this->shirts(['S', 'L']);
        $this->documents->submit($this->receipt($small->id), $this->admin);

        $message = $this->refused(fn () => $this->documents->delete($small, $this->admin))['id'][0];
        $this->assertStringContainsString('It is used in: Stock Entry (1).', $message);
        $this->assertStringContainsString('has 2 variants', $this->refused(fn () => $this->documents->delete($tee, $this->admin))['id'][0], 'The API never deletes variants by surprise');

        // The button exists for the question, not beside the others.
        $props = $this->get(self::HOST.'/next/d/item/'.$tee->id)->viewData('page')['props'];
        $this->assertTrue(collect($props['actions'])->firstWhere('name', 'disable')['hidden']);
        $this->post(self::HOST."/next/d/item/{$tee->id}/actions/disable")->assertSessionHasNoErrors();
        $this->assertSame([false, false, false], DB::table('items')->whereIn('id', [$tee->id, $small->id, $large->id])->pluck('is_enabled')->all());
        // Already off: the question only says why.
        $this->assertArrayNotHasKey('action', $this->get(self::HOST.'/next/d/item/'.$tee->id)->viewData('page')['props']['steps']['delete']);
    }

    public function test_a_variant_older_than_an_attribute_can_still_be_disabled(): void
    {
        [$tee, $small] = $this->shirts(['S']);
        $this->receipt($small->id);
        app(ItemVariants::class)->save($tee, [$this->size, $this->modules], [], $this->admin);

        $this->post(self::HOST."/next/d/item/{$tee->id}/actions/disable")->assertSessionHasNoErrors();
        $this->assertSame([false, false], DB::table('items')->whereIn('id', [$tee->id, $small->id])->pluck('is_enabled')->all());
        // Its form lists the new attribute, and that one does need a value.
        $row = DB::table('item_variant_attributes')->where(['parent_type' => 'item', 'parent_id' => $small->id])->first();
        $this->assertArrayHasKey('attributes', $this->refused(fn () => $this->documents->update($small->refresh(), ['attributes' => [
            ['id' => $row->id, 'attribute_id' => $this->size, 'attribute_value' => 'S'], ['attribute_id' => $this->modules, 'attribute_value' => null]]], $this->admin)));
    }

    public function test_deleting_and_disabling_one_variant_on_the_variants_page(): void
    {
        [$tee, $small, $large] = $this->shirts(['S', 'L']);
        $cup = $this->item('CUP', 'Cup');
        $this->receipt($small->id);
        $page = self::HOST."/next/items/{$tee->id}/variants";
        $props = $this->get($page)->viewData('page')['props'];
        $this->assertTrue($props['canDelete']);
        $this->assertSame(['It is used in: Stock Entry (1).', null], array_column($props['variants'], 'usedIn'));

        $this->delete("{$page}/{$large->id}")->assertRedirect("/next/items/{$tee->id}/variants");
        $this->delete("{$page}/{$small->id}");
        $this->delete("{$page}/{$cup->id}")->assertNotFound();
        $this->assertSame([$small->id], DB::table('items')->where('variant_of_id', $tee->id)->pluck('id')->all());

        $this->post("{$page}/{$small->id}/disable")->assertRedirect("/next/items/{$tee->id}/variants");
        $this->assertFalse(DB::table('items')->where('id', $small->id)->value('is_enabled'));
        $this->assertTrue(DB::table('items')->where('id', $tee->id)->value('is_enabled'));
    }

    public function test_tills_forget_deleted_items(): void
    {
        $cup = $this->item('CUP', 'Cup');
        $profile = (object) ['price_list_id' => null, 'warehouse_id' => (int) DB::table('warehouses')->value('id'), 'company_id' => $this->company->id];
        $since = now()->subMinute()->toIso8601String();
        $this->assertSame([], app(PosCatalogue::class)->build($profile, 'en', $since)['removed']);
        $this->documents->delete($cup, $this->admin);
        $this->assertSame([$cup->id], app(PosCatalogue::class)->build($profile, 'en', $since)['removed']);
    }

    /** @return list<Document> T-shirt, then a variant for each size */
    private function shirts(array $sizes): array
    {
        $tee = $this->item('TEE', 'T-shirt');
        app(ItemVariants::class)->save($tee, [$this->size], array_map(fn ($s) => ['values' => [$this->size => [$s]]], $sizes), $this->admin);

        return [$tee->refresh(), ...Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $tee->id)->orderBy('id')->get()->all()];
    }

    private function attribute(string $name, array $values, bool $several = false): int
    {
        return $this->documents->create(DocType::named('item_attribute'), ['attribute_name' => $name, 'allows_several' => $several,
            'values' => array_map(fn ($v) => ['attribute_value' => $v], $values)], $this->admin)->id;
    }

    private function item(string $code, string $name, array $extra = []): Document
    {
        return $this->documents->create(DocType::named('item'), $extra + ['name' => $code, 'item_name' => $name] + $this->base(), $this->admin);
    }

    private function base(): array
    {
        return ['item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')];
    }

    private function price(int $item): void
    {
        $this->documents->create(DocType::named('item_price'), ['item_id' => $item, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '10'], $this->admin);
    }

    private function receipt(int $item): Document
    {
        return $this->documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $item, 'qty' => '1', 'basic_rate' => '10', 't_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id')]]], $this->admin);
    }

    /** @return array<string, list<string>> */
    private function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Zanix did it.');
    }
}

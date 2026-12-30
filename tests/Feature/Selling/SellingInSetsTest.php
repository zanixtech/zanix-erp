<?php

namespace Tests\Feature\Selling;

use App\Inventory\ItemVariants;
use App\Inventory\Labels;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Pos\HeldSale;
use App\Pos\HeldSales;
use App\Selling\PriceLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** Selling several of one item as a set: a unit with its own price and barcode (Aga, 2026-12-27). */
class SellingInSetsTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    private DocumentService $documents;

    private Document $profile;

    private Document $shift;

    private int $main;

    private int $cash;

    private int $piece;

    private int $set;

    private int $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->piece = (int) DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $this->set = (int) DB::table('uoms')->where('uom_name', 'Set')->value('id');
        $this->list = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');
        $this->cash = (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
        $walkIn = $this->make('customer', ['name' => 'WALK-IN', 'is_walk_in' => true, 'customer_name' => 'Walk-in', 'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')])->id;
        $this->profile = $this->make('pos_profile', ['profile_name' => 'Till', 'company_id' => $this->company->id, 'warehouse_id' => $this->main, 'customer_id' => $walkIn, 'cash_method_id' => $this->cash]);
        $this->shift = $this->make('pos_shift', ['pos_profile_id' => $this->profile->id, 'counts' => [['payment_method_id' => $this->cash, 'opening_amount' => '0']]]);
    }

    public function test_the_till_knows_each_units_price_and_barcodes(): void
    {
        $tee = $this->tee();
        $this->assertSame(['111'], $this->catalogue($tee)['barcodes']);
        $this->assertEquals([['id' => $this->set, 'name' => 'Set', 'factor' => 6, 'price' => '60000.000', 'barcodes' => ['666']]], $this->catalogue($tee)['units'], 'Without its own price, six pieces');

        $this->price($tee, '50000', $this->set);
        $this->assertSame('50000.000', $this->catalogue($tee)['units'][0]['price']);

        // The till's prices are the server's, for a variant that takes its main item's too.
        $variant = $this->variants(['S'])[0];
        $this->price($variant->variant_of_id, '9000');
        $this->price($variant->variant_of_id, '48000', $this->set);
        foreach ([[$this->catalogue($variant->id)['price'], null], [$this->catalogue($variant->id)['units'][0]['price'], $this->set]] as [$price, $uom]) {
            $this->assertSame(app(PriceLookup::class)->rate($variant->id, $this->list, $uom, now()->toDateString())['rate'], $price);
        }
    }

    public function test_changes_to_units_and_barcodes_reach_the_till(): void
    {
        $tee = $this->tee();
        $variant = $this->variants(['S'])[0];
        DB::table('document_activities')->update(['created_at' => now()->subHour()]);
        foreach (['items', 'item_prices', 'item_barcodes'] as $table) {
            DB::table($table)->update(['updated_at' => now()->subHour()]);
        }
        $since = now()->subMinute()->toIso8601String();
        $this->assertSame([], $this->changed($since));

        $this->documents->update($tee, ['barcodes' => []], $this->admin);
        $this->assertSame([$tee->id], $this->changed($since), 'A barcode taken off');
        $this->price($variant->variant_of_id, '9000');
        $this->assertContains($variant->id, $this->changed($since), 'Its main item\'s price is its price');
    }

    public function test_sets_and_pieces_sell_return_and_print_by_their_unit(): void
    {
        $tee = $this->tee();
        $this->price($tee, '50000', $this->set);
        $this->receive($tee->id, '20');

        $lines = [['item_id' => $tee->id, 'uom_id' => $this->set, 'qty' => '2'], ['item_id' => $tee->id, 'qty' => '1']];
        $quote = $this->api("shifts/{$this->shift->id}/quote", ['lines' => $lines])->assertOk()->json('lines');
        $this->assertSame([[$this->set, 'Set', '50000.000'], [null, null, '10000.000']], array_map(fn ($l) => [$l['uom_id'], $l['uom'], $l['rate']], $quote));

        $sale = $this->sell($lines, '110000')->assertOk()->json();
        $this->assertSame('7.000000', $this->stock($tee->id), '2 × 6 + 1 left the shelf');
        $this->get($sale['receipt_url'])->assertOk()->assertSee('2 Set ×')->assertDontSee('1 Piece');

        // One set comes back on the receipt, one without it.
        $found = $this->getJson(self::HOST."/pos-api/shifts/{$this->shift->id}/sale?number=".$sale['name'])->assertOk()->json();
        $this->assertSame(['Set', null], array_column($found['lines'], 'uom'));
        $this->api("shifts/{$this->shift->id}/refund", ['client_id' => (string) Str::uuid(), 'invoice_id' => $sale['id'], 'payment_method_id' => $this->cash,
            'lines' => [['invoice_detail_id' => $found['lines'][0]['invoice_detail_id'], 'qty' => '1']]])->assertOk()->assertJsonPath('grand_total', '50000.000');
        $this->assertSame('13.000000', $this->stock($tee->id));

        $this->admin->forceFill(['approval_pin' => Hash::make('4321')])->save();
        $this->api("shifts/{$this->shift->id}/refund", ['client_id' => (string) Str::uuid(), 'without_receipt' => true, 'payment_method_id' => $this->cash, 'approval_pin' => '4321',
            'lines' => [['item_id' => $tee->id, 'uom_id' => $this->set, 'qty' => '1']]])->assertOk()->assertJsonPath('grand_total', '50000.000');
        $this->assertSame('19.000000', $this->stock($tee->id));

        $this->getJson(self::HOST."/pos-api/shifts/{$this->shift->id}/price/{$tee->id}?uom={$this->set}")->assertOk()->assertJsonPath('uom', 'Set')->assertJsonPath('stock_uom', 'Piece')->assertJsonPath('price', '50000.000');
    }

    public function test_a_promotions_amount_is_for_each_piece_in_a_set(): void
    {
        $tee = $this->tee();
        $rate = fn () => array_column($this->api("shifts/{$this->shift->id}/quote", ['lines' => [['item_id' => $tee->id, 'qty' => '1'], ['item_id' => $tee->id, 'uom_id' => $this->set, 'qty' => '1']]])->assertOk()->json('lines'), 'rate');
        $rule = fn (array $gives) => $this->make('pricing_rule', $gives + ['title' => 'Promotion '.json_encode($gives), 'company_id' => $this->company->id, 'applies_to' => 'Selling', 'apply_on' => 'Item', 'item_id' => $tee->id])->id;

        $rule(['rule_type' => 'Discount Amount', 'discount_amount' => '1000']);
        $this->assertSame(['9000.000', '54000.000'], $rate());
        DB::table('pricing_rules')->delete();
        $rule(['rule_type' => 'Fixed Rate', 'fixed_rate' => '9000']);
        $this->assertSame(['9000.000', '54000.000'], $rate());
        $this->price($tee, '50000', $this->set);
        $this->assertSame(['9000.000', '50000.000'], $rate(), 'The set\'s own price is lower already');
    }

    public function test_a_set_comes_back_as_it_was_sold_after_the_unit_is_corrected_or_removed(): void
    {
        $tee = $this->tee();
        $this->price($tee, '50000', $this->set);
        $this->receive($tee->id, '20');
        $sale = $this->sell([['item_id' => $tee->id, 'uom_id' => $this->set, 'qty' => '3']], '150000')->assertOk()->json();
        $this->assertSame('2.000000', $this->stock($tee->id));
        $line = DB::table('sales_invoice_items')->where('parent_id', $sale['id'])->value('id');
        $back = fn () => $this->api("shifts/{$this->shift->id}/refund", ['client_id' => (string) Str::uuid(), 'invoice_id' => $sale['id'], 'payment_method_id' => $this->cash,
            'lines' => [['invoice_detail_id' => $line, 'qty' => '1']]])->assertOk()->assertJsonPath('grand_total', '50000.000');

        DB::table('item_uoms')->where('parent_id', $tee->id)->update(['conversion_factor' => '4']);
        $back();
        $this->assertSame('8.000000', $this->stock($tee->id), 'Six left, six come back');
        $this->documents->update($tee->refresh(), ['uoms' => [], 'barcodes' => []], $this->admin);
        $back();
        $this->assertSame('14.000000', $this->stock($tee->id));
    }

    public function test_an_offline_sale_keeps_the_price_of_each_unit(): void
    {
        $tee = $this->tee();
        $this->receive($tee->id, '20');
        $sale = ['client_id' => (string) Str::uuid(), 'sold_at' => now()->subHour()->toIso8601String(), 'cash' => '59500',
            'lines' => [['item_id' => $tee->id, 'uom_id' => null, 'qty' => '1', 'rate' => '9500'], ['item_id' => $tee->id, 'uom_id' => $this->set, 'uom' => 'Set', 'qty' => '1', 'rate' => '50000']]];
        $this->api("shifts/{$this->shift->id}/offline", $sale)->assertOk()->assertJsonPath('status', 'done');
        $this->assertSame([['9500.000', '1.000000'], ['50000.000', '6.000000']], DB::table('sales_invoice_items')->orderBy('idx')->get()->map(fn ($l) => [(string) $l->rate, (string) $l->stock_qty])->all());
        $this->assertNull(DB::table('sales_invoices')->value('pos_review'));

        $held = new HeldSale;
        $held->payload = json_encode(['lines' => [['item_id' => $tee->id, 'uom_id' => $this->set, 'qty' => '10'], ['item_id' => $tee->id, 'qty' => '1.5']]]);
        $this->assertSame('10 Set × T-shirt, 1.5 × T-shirt', HeldSales::describe($held));
    }

    public function test_a_set_comes_whole_from_one_batch(): void
    {
        $pills = $this->item('PILLS', 'Pills', ['has_batch_no' => true, 'uoms' => [['uom_id' => $this->set, 'conversion_factor' => '6']]]);
        $this->price($pills, '1000');
        $sooner = $this->make('batch', ['batch_no' => 'B-1', 'item_id' => $pills->id, 'expiry_date' => now()->addDays(10)->toDateString()])->id;
        $later = $this->make('batch', ['batch_no' => 'B-2', 'item_id' => $pills->id, 'expiry_date' => now()->addDays(60)->toDateString()])->id;
        $this->receive($pills->id, '8', $sooner);
        $this->receive($pills->id, '7', $later);

        // The set takes 6 of the first batch, so the three pieces take its last 2 and 1 of the next.
        $sale = $this->sell([['item_id' => $pills->id, 'uom_id' => $this->set, 'qty' => '1'], ['item_id' => $pills->id, 'qty' => '3']], '9000')->assertOk()->json('id');
        $this->assertSame([[$sooner, '6.000000'], [$sooner, '2.000000'], [$later, '1.000000']], DB::table('sales_invoice_items')->where('parent_id', $sale)->orderBy('idx')->get()
            ->map(fn ($l) => [(int) $l->batch_id, (string) $l->stock_qty])->all());
        $this->sell([['item_id' => $pills->id, 'uom_id' => $this->set, 'qty' => '2']], '12000')->assertUnprocessable()
            ->assertJsonPath('errors.lines.0', 'Only 1 × Set of Pills can be taken here from batches that haven\'t expired, each from one batch. Sell the rest in the stock unit.');
    }

    public function test_a_barcode_is_for_a_unit_the_item_has(): void
    {
        $tee = $this->tee();
        $carton = (int) DB::table('uoms')->where('uom_name', 'Carton')->value('id');
        $this->assertStringContainsString('no Carton under Other Units', $this->refused(fn () => $this->documents->update($tee, ['barcodes' => [['barcode' => '777', 'uom_id' => $carton]]], $this->admin))['barcodes.0.uom_id'][0]);
        $this->assertArrayHasKey('barcodes.1.uom_id', $this->refused(fn () => $this->documents->update($tee->refresh(), ['uoms' => []], $this->admin)), 'Its barcode still needs the unit');

        $this->documents->update($tee->refresh(), ['barcodes' => [['barcode' => '666', 'uom_id' => $this->set], ['barcode' => '111', 'uom_id' => $this->piece]]], $this->admin);
        $this->assertNull(DB::table('item_barcodes')->where('barcode', '111')->value('uom_id'), 'The stock unit is the empty one');
        $label = (new \ReflectionMethod(Labels::class, 'label'))->invoke(app(Labels::class), $tee->id, 'en');
        $this->assertSame('111', $label['barcode'], 'A label is for one piece');
        $this->documents->update($tee->refresh(), ['barcodes' => [['barcode' => '666', 'uom_id' => $this->set]]], $this->admin);
        $this->assertSame('TEE-ONE', (new \ReflectionMethod(Labels::class, 'label'))->invoke(app(Labels::class), $tee->id, 'en')['barcode'], 'Never the set\'s barcode on one piece');
    }

    public function test_units_reach_the_variants(): void
    {
        [$small, $large] = $this->variants(['S', 'L'], []);
        $tee = Document::for(DocType::named('item'))->newQuery()->find($small->variant_of_id);
        $this->assertSame([[], []], [$this->units($small->id), $this->units($large->id)]);

        $tee = $this->documents->update($tee, ['uoms' => [['uom_id' => $this->set, 'conversion_factor' => '60']]], $this->admin);
        $this->assertSame([$this->set => '60.000000000'], $this->units($small->id));

        // A correction follows, except where a variant has its own.
        $this->documents->update($large->refresh(), ['uoms' => [['uom_id' => $this->set, 'conversion_factor' => '4']]], $this->admin);
        $row = $this->documents->rows($tee, 'uoms')[0]->id;
        $tee = $this->documents->update($tee->refresh(), ['uoms' => [['id' => $row, 'uom_id' => $this->set, 'conversion_factor' => '6']]], $this->admin);
        $this->assertSame([[$this->set => '6.000000000'], [$this->set => '4.000000000']], [$this->units($small->id), $this->units($large->id)]);

        // Made from the item form.
        $medium = $this->item('TEE-M', 'T-shirt M', ['variant_of_id' => $tee->id, 'attributes' => [['attribute_id' => DB::table('item_attributes')->where('attribute_name', 'Fit')->value('id'), 'attribute_value' => 'M']]]);
        $this->assertSame([$this->set => '6.000000000'], $this->units($medium->id));

        $this->documents->update($tee->refresh(), ['uoms' => []], $this->admin);
        $this->assertSame([$this->set => '6.000000000'], $this->units($small->id), 'It may have prices and barcodes for it');
    }

    public function test_the_variants_page_prices_pieces_and_sets(): void
    {
        $this->withoutVite();
        [$small, $large] = $this->variants(['S', 'L']);
        $page = self::HOST."/next/items/{$small->variant_of_id}/variants";
        $fit = DB::table('item_attributes')->where('attribute_name', 'Fit')->value('id');
        $this->post($page, ['attributes' => [$fit], 'rows' => [['name' => '', 'values' => [$fit => ['M']], 'prices' => [
            ['price_list_id' => $this->list, 'uom_id' => '', 'rate' => '10000'], ['price_list_id' => $this->list, 'uom_id' => $this->set, 'rate' => '50000']]]]])->assertSessionHasNoErrors();
        $props = $this->get($page)->assertOk()->viewData('page')['props'];
        $this->assertSame(['Piece', [['id' => $this->set, 'name' => 'Set']], true], [$props['stockUnit'], $props['units'], $props['canPrice']]);
        $this->assertSame([['list' => 'Standard Selling', 'unit' => null, 'rate' => '10000'], ['list' => 'Standard Selling', 'unit' => 'Set', 'rate' => '50000']], array_map(fn ($p) => array_diff_key($p, ['id' => 1, 'from' => 1]), collect($props['variants'])->last()['prices']));

        // One price for those shown: a new one, then changed, also when it started on a date.
        $this->price($large, '40000', $this->set, now()->subDay()->toDateString());
        $both = ['variants' => [$small->id, $large->id], 'price_list_id' => $this->list, 'uom_id' => $this->set];
        $this->post("{$page}/prices", $both + ['rate' => '45000'])->assertSessionHasNoErrors();
        foreach ([$small, $large] as $variant) {
            $this->assertSame('45000.000', app(PriceLookup::class)->rate($variant->id, $this->list, $this->set, now()->toDateString())['rate']);
        }
        $this->assertSame(2, DB::table('item_prices')->whereIn('item_id', [$small->id, $large->id])->count(), 'Changed, not added twice');
        $this->post("{$page}/prices", $both + ['rate' => '-5'])->assertSessionHasErrors('price');

        $other = $this->item('CUP', 'Cup');
        $this->post("{$page}/prices", ['variants' => [$other->id], 'price_list_id' => $this->list, 'rate' => '1']);
        $this->assertSame(0, DB::table('item_prices')->where('item_id', $other->id)->count(), 'Only this item\'s variants');
    }

    public function test_a_variants_prices_are_edited_on_the_page_and_are_the_same_everywhere(): void
    {
        $this->withoutVite();
        [$small, $large] = $this->variants(['S', 'L']);
        $main = $small->variant_of_id;
        $page = self::HOST."/next/items/{$main}/variants";
        $row = fn (Document $v) => collect($this->get($page)->assertOk()->viewData('page')['props']['variants'])->firstWhere('id', $v->id);
        $brief = fn (array $prices) => array_map(fn ($p) => [$p['unit'], $p['rate']], $prices);

        // Without its own, it shows what it sells at: the main item's.
        $this->price($main, '10000');
        $this->price($main, '55000', $this->set);
        $this->assertSame([[], [[null, '10000'], ['Set', '55000']]], [$row($small)['prices'], $brief($row($small)['inherited'])]);

        // Added on its row; the server, the till and Item Price have it.
        $this->put("{$page}/{$small->id}/prices", ['prices' => [['price_list_id' => $this->list, 'uom_id' => '', 'rate' => '12000'], ['price_list_id' => $this->list, 'uom_id' => $this->set, 'rate' => '60000']]])->assertSessionHasNoErrors();
        $this->assertSame([[[null, '12000'], ['Set', '60000']], []], [$brief($row($small)['prices']), $row($small)['inherited']]);
        $this->assertSame(['12000.000', '60000.000'], [$this->catalogue($small)['price'], $this->catalogue($small)['units'][0]['price']]);
        [$piece, $set] = array_column($row($small)['prices'], 'id');

        // Changed under Item Price while the row was open: what wasn't touched on the row stays as it is there.
        $this->documents->update(Document::for(DocType::named('item_price'))->newQuery()->find($piece), ['price_list_rate' => '13000'], $this->admin);
        $this->put("{$page}/{$small->id}/prices", ['prices' => [['id' => $piece, 'rate' => '12000', 'was' => '12000'], ['id' => $set, 'rate' => '61000', 'was' => '60000']]])->assertSessionHasNoErrors();
        $this->assertSame([[null, '13000'], ['Set', '61000']], $brief($row($small)['prices']));

        // A mistake names its row, and nothing is saved.
        $this->put("{$page}/{$small->id}/prices", ['prices' => [['id' => $piece, 'rate' => '1', 'was' => '13000'], ['id' => $set, 'rate' => '', 'was' => '61000'], ['price_list_id' => $this->list, 'uom_id' => $this->set, 'rate' => '5']]])
            ->assertSessionHasErrors(['prices.1', 'prices.2']);
        $this->assertSame([[null, '13000'], ['Set', '61000']], $brief($row($small)['prices']));

        // Removed: back to the main item's price, and the till hears of it.
        foreach (['items', 'item_prices', 'item_barcodes'] as $table) {
            DB::table($table)->update(['updated_at' => now()->subHour()]);
        }
        DB::table('document_activities')->update(['created_at' => now()->subHour()]);
        $since = now()->subMinute()->toIso8601String();
        $this->put("{$page}/{$small->id}/prices", ['prices' => [], 'removed' => [$piece, $set]])->assertSessionHasNoErrors();
        $this->assertSame([$small->id], $this->changed($since));
        $this->assertSame('10000.000', $this->catalogue($small)['price']);

        // One that would be saved and never used is refused: the price in use started on a date.
        $this->price($small, '40000', null, now()->subDay()->toDateString());
        $new = ['prices' => [['price_list_id' => $this->list, 'uom_id' => '', 'rate' => '45000']]];
        $this->put("{$page}/{$small->id}/prices", $new)->assertSessionHasErrors(['prices.0' => 'This variant already has a price in this list for this unit. Change that one instead.']);
        $this->put("{$page}/{$small->id}/prices", $new + ['removed' => array_column($row($small)['prices'], 'id')])->assertSessionHasNoErrors();
        $this->assertSame('45000.000', $this->catalogue($small)['price']);

        // Only the variant's own prices, and only this item's variants.
        $theirs = DB::table('item_prices')->where('item_id', $main)->value('id');
        $this->put("{$page}/{$small->id}/prices", ['prices' => [['id' => $theirs, 'rate' => '1', 'was' => '2']], 'removed' => [$theirs]])->assertSessionHasErrors('prices.0');
        $this->assertSame('10000.000', (string) DB::table('item_prices')->where('id', $theirs)->value('price_list_rate'));
        $this->put("{$page}/{$this->item('CUP', 'Cup')->id}/prices", ['prices' => []])->assertNotFound();

        // From a variant, one click to the page.
        $actions = collect($this->get(self::HOST.'/next/d/item/'.$large->id)->assertOk()->viewData('page')['props']['actions']);
        $this->assertSame('Variants and prices', $actions->firstWhere('name', 'allVariants')['label'] ?? null);
    }

    public function test_a_variant_counted_in_another_unit_is_priced_in_its_own_units(): void
    {
        $this->withoutVite();
        [$small, $large] = $this->variants(['S', 'L']);
        $page = self::HOST."/next/items/{$small->variant_of_id}/variants";
        // One variant is counted in sets and isn't sold by the piece.
        $this->documents->update($large, ['stock_uom_id' => $this->set, 'uoms' => []], $this->admin);
        $shown = collect($this->get($page)->assertOk()->viewData('page')['props']['variants'])->keyBy('id');
        $this->assertSame(['Piece', ['Set']], [$shown[$small->id]['stockUnit']['name'], array_column($shown[$small->id]['units'], 'name')]);
        $this->assertSame(['Set', []], [$shown[$large->id]['stockUnit']['name'], $shown[$large->id]['units']]);

        // From the main item it shows the one price it sells at.
        $this->price($small->variant_of_id, '10000');
        $this->price($small->variant_of_id, '55000', $this->set);
        $inherited = fn (Document $v) => array_map(fn ($p) => [$p['unit'], $p['rate']], collect($this->get($page)->viewData('page')['props']['variants'])->firstWhere('id', $v->id)['inherited']);
        $this->assertSame([[[null, '10000'], ['Set', '55000']], [['Set', '10000']]], [$inherited($small), $inherited($large)]);
        $this->assertSame('10000.000', app(PriceLookup::class)->rate($large->id, $this->list, null, now()->toDateString())['rate']);

        // "Piece" for both: never saved as the price of a set.
        $both = ['variants' => [$small->id, $large->id], 'price_list_id' => $this->list];
        $this->post("{$page}/prices", $both + ['uom_id' => '', 'rate' => '1000'])->assertSessionHasErrors('price');
        $this->assertSame(0, DB::table('item_prices')->whereIn('item_id', [$small->id, $large->id])->count());

        // "Set" for both: a set of the one, and the stock unit of the other, once.
        foreach (['50000', '52000'] as $rate) {
            $this->post("{$page}/prices", $both + ['uom_id' => $this->set, 'rate' => $rate])->assertSessionHasNoErrors();
        }
        $this->assertSame([['Set'], ['Set']], collect($this->get($page)->viewData('page')['props']['variants'])->map(fn ($v) => array_column($v['prices'], 'unit'))->all());
        $this->assertSame([[$this->set, '52000.000'], [null, '52000.000']], DB::table('item_prices')->whereIn('item_id', [$small->id, $large->id])->orderBy('item_id')->get()->map(fn ($p) => [$p->uom_id, $p->price_list_rate])->all());
    }

    public function test_prices_are_shown_only_to_who_may_read_them(): void
    {
        $this->withoutVite();
        [$small] = $this->variants(['S']);
        $this->price($small, '10000');
        $this->price($small->variant_of_id, '55000', $this->set);
        $roles = app(RoleManager::class);
        $role = $roles->create('Stock Clerk');
        $roles->setPermissions($role, [DocType::named('item')->id => ['read', 'create', 'write']]);
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $clerk->roles()->attach($role);
        $props = $this->actingAs($clerk)->get(self::HOST."/next/items/{$small->variant_of_id}/variants")->assertOk()->viewData('page')['props'];
        $this->assertSame([false, false, false, [], []], [$props['seesPrices'], $props['canAddPrices'], $props['canPrice'], $props['variants'][0]['prices'], $props['variants'][0]['inherited']]);
    }

    public function test_an_own_piece_price_hides_the_main_items_set_price(): void
    {
        $this->withoutVite();
        [$small] = $this->variants(['S']);
        $this->price($small->variant_of_id, '55000', $this->set);
        $this->price($small, '10000');
        $this->price($small, '9000', null, now()->addWeek()->toDateString());
        $variant = $this->get(self::HOST."/next/items/{$small->variant_of_id}/variants")->viewData('page')['props']['variants'][0];
        $this->assertSame([], $variant['inherited'], 'A set is six of its own pieces');
        $this->assertSame('60000.000', app(PriceLookup::class)->rate($small->id, $this->list, $this->set, now()->toDateString())['rate']);
        $this->assertSame([null, now()->addWeek()->toDateString()], array_column($variant['prices'], 'from'));
    }

    private function tee(): Document
    {
        $tee = $this->item('TEE-ONE', 'T-shirt', ['uoms' => [['uom_id' => $this->set, 'conversion_factor' => '6']], 'barcodes' => [['barcode' => '111'], ['barcode' => '666', 'uom_id' => $this->set]]]);
        $this->price($tee, '10000');

        return $tee;
    }

    /** @return list<Document> */
    private function variants(array $fits, ?array $uoms = null): array
    {
        $fit = $this->make('item_attribute', ['attribute_name' => 'Fit', 'values' => array_map(fn ($v) => ['attribute_value' => $v], ['S', 'M', 'L'])])->id;
        $main = $this->item('TEE', 'T-shirts', ['uoms' => $uoms ?? [['uom_id' => $this->set, 'conversion_factor' => '6']]]);
        app(ItemVariants::class)->save($main, [$fit], array_map(fn ($v) => ['values' => [$fit => [$v]]], $fits), $this->admin);

        return Document::for(DocType::named('item'))->newQuery()->where('variant_of_id', $main->id)->orderBy('id')->get()->all();
    }

    private function item(string $code, string $name, array $extra = []): Document
    {
        return $this->make('item', $extra + ['name' => $code, 'item_name' => $name, 'stock_uom_id' => $this->piece, 'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id')]);
    }

    private function make(string $type, array $data): Document
    {
        return $this->documents->create(DocType::named($type), $data, $this->admin);
    }

    private function price(Document|int $item, string $rate, ?int $uom = null, ?string $from = null): void
    {
        $this->make('item_price', ['item_id' => $item instanceof Document ? $item->id : $item, 'price_list_id' => $this->list, 'price_list_rate' => $rate, 'uom_id' => $uom, 'valid_from' => $from]);
    }

    private function receive(int $item, string $qty, ?int $batch = null): void
    {
        $this->documents->submit($this->make('stock_entry', ['stock_entry_type' => 'Material Receipt', 'posting_date' => now()->toDateString(),
            'items' => [['item_id' => $item, 'qty' => $qty, 'basic_rate' => '500', 't_warehouse_id' => $this->main, 'batch_id' => $batch]]]), $this->admin);
    }

    private function sell(array $lines, string $cash)
    {
        return $this->api("shifts/{$this->shift->id}/checkout", ['client_id' => (string) Str::uuid(), 'lines' => $lines, 'payments' => [['payment_method_id' => $this->cash, 'amount' => $cash]]]);
    }

    private function api(string $path, array $data)
    {
        return $this->postJson(self::HOST.'/pos-api/'.$path, $data);
    }

    private function catalogue(Document|int $item): array
    {
        return collect($this->getJson(self::HOST."/pos-api/catalogue/{$this->profile->id}")->assertOk()->json('items'))->firstWhere('id', $item instanceof Document ? $item->id : $item);
    }

    /** @return list<int> */
    private function changed(string $since): array
    {
        return collect($this->getJson(self::HOST."/pos-api/catalogue/{$this->profile->id}?since=".urlencode($since))->assertOk()->json('items'))->pluck('id')->sort()->values()->all();
    }

    private function stock(int $item): string
    {
        return (string) DB::table('bins')->where(['item_id' => $item, 'warehouse_id' => $this->main])->value('actual_qty');
    }

    /** @return array<int, string> */
    private function units(int $item): array
    {
        return DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item])->pluck('conversion_factor', 'uom_id')->map(fn ($f) => (string) $f)->all();
    }

    private function refused(callable $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('It should have been refused.');
    }
}

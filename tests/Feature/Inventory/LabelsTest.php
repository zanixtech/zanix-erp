<?php

namespace Tests\Feature\Inventory;

use App\Inventory\InventoryDocTypes as T;
use App\Inventory\Labels;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Metadata\MetadataTestCase;

class LabelsTest extends MetadataTestCase
{
    private int $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->item = app(DocumentService::class)->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id'),
            'barcodes' => [['barcode' => '4006381333931', 'barcode_type' => 'EAN']], '_translations' => ['item_name' => ['ar' => 'مروحة سقفية']]], $this->admin)->id;
    }

    public function test_labels_are_printed_one_per_page_on_a_roll_and_three_across_on_a_sheet(): void
    {
        $roll = app(Labels::class)->pdf([[$this->item, 3]], 'roll-50x25', 'ar');
        $this->assertStringStartsWith('%PDF', $roll);
        $this->assertSame(3, preg_match_all('#/Type\s*/Page\b#', $roll), 'One label per page');

        $sheet = app(Labels::class)->pdf([[$this->item, 5]], 'a4-3x8', 'en');
        $this->assertSame(1, preg_match_all('#/Type\s*/Page\b#', $sheet), 'Five labels fit on one A4 sheet');
    }

    public function test_ean_barcodes_are_recognised_by_their_check_digit(): void
    {
        $this->assertTrue(Labels::isEan13('4006381333931'));
        $this->assertFalse(Labels::isEan13('4006381333932'), 'Wrong check digit: printed as Code 128 instead');
        $this->assertFalse(Labels::isEan13('FAN-01'));
    }

    public function test_the_label_route_needs_read_access_and_returns_a_pdf(): void
    {
        $this->get(route('zanix.labels', ['subdomain' => 'acme', 'items' => $this->item.':2', 'size' => 'roll-38x25', 'lang' => 'ckb']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs(app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']));
        $this->get(route('zanix.labels', ['subdomain' => 'acme', 'items' => $this->item.':2']))->assertForbidden();
    }

    public function test_print_labels_from_an_item_and_from_a_receipt(): void
    {
        $this->withoutVite();
        $base = 'http://acme.zanix.test/next/d';

        $url = $this->labelsLink($this->post($base.'/item/'.$this->item.'/actions/printLabels', ['data' => ['count' => 4, 'size' => 'a4-3x8', 'lang' => 'ar']]));
        $this->assertSame(['items' => $this->item.':4', 'size' => 'a4-3x8', 'lang' => 'ar'], $this->queryOf($url));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $documents = app(DocumentService::class);
        $receipt = $documents->submit($documents->create(DocType::named('stock_entry'), ['stock_entry_type' => T::RECEIPT, 'posting_date' => now()->toDateString(), 'items' => [
            ['item_id' => $this->item, 'qty' => '12', 'basic_rate' => '1000', 't_warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id')],
        ]], $this->admin), $this->admin);

        $this->assertContains('printLabels', array_column($this->get($base.'/stock_entry/'.$receipt->id)->inertiaProps('actions'), 'name'));
        session()->forget(NoticeDisplay::SESSION_KEY);
        $url = $this->labelsLink($this->post($base.'/stock_entry/'.$receipt->id.'/actions/printLabels', ['data' => ['size' => 'roll-50x25', 'lang' => 'en']]));
        $this->assertSame(['items' => $this->item.':12', 'size' => 'roll-50x25', 'lang' => 'en'], $this->queryOf($url), 'One label per piece received');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    /** The PDF comes as an "Open" link on the notice: browsers block windows the page opens by itself. */
    private function labelsLink(TestResponse $response): string
    {
        $response->assertRedirect()->assertSessionHasNoErrors();
        $notice = session(NoticeDisplay::SESSION_KEY)[0];
        $this->assertSame('success', $notice['level']);

        return $notice['links'][0]['url'];
    }

    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }
}

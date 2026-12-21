<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Selling\Approvals;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

class PricingRulesTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $customer;

    private int $drill;

    private int $bosch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->bosch = $this->documents->create(DocType::named('brand'), ['brand_name' => 'Bosch'], $this->admin)->id;
        $this->drill = $this->documents->create(DocType::named('item'), ['name' => 'DRILL', 'item_name' => 'Drill', 'is_stock_item' => false, 'brand_id' => $this->bosch,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->documents->create(DocType::named('item_price'), ['item_id' => $this->drill, 'price_list_id' => DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id'), 'price_list_rate' => '100000'], $this->admin);
    }

    public function test_a_brand_discount_applies_in_its_week_only(): void
    {
        $this->rule(['title' => '10% off Bosch', 'apply_on' => 'Brand', 'brand_id' => $this->bosch, 'discount_percentage' => '10',
            'valid_from' => now()->startOfWeek()->toDateString(), 'valid_upto' => now()->endOfWeek()->toDateString()]);

        $line = $this->line($this->invoice([['item_id' => $this->drill, 'qty' => '1']]));
        $this->assertSame(['10.000000000', '90000.000'], [(string) $line->discount_percentage, (string) $line->rate]);
        $this->assertNotNull($line->pricing_rule_id);

        $later = $this->line($this->invoice([['item_id' => $this->drill, 'qty' => '1']], ['posting_date' => now()->endOfWeek()->addDay()->toDateString()]));
        $this->assertSame([null, '100000.000'], [$later->discount_percentage, (string) $later->rate]);
    }

    public function test_buy_two_get_one_free_follows_the_quantity(): void
    {
        $this->rule(['title' => 'Buy 2 get 1', 'apply_on' => 'Item', 'item_id' => $this->drill, 'rule_type' => 'Free Item', 'min_qty' => '2', 'free_qty' => '1']);

        $invoice = $this->invoice([['item_id' => $this->drill, 'qty' => '4']]);
        $this->assertSame([['4.000000', false, '400000.000'], ['2.000000', true, '0.000']], $this->lines($invoice));

        $first = $this->documents->rows($invoice, 'items')->first();
        $invoice = $this->documents->update($invoice, ['items' => [['id' => $first->id, 'item_id' => $this->drill, 'qty' => '3']]], $this->admin);
        $this->assertSame([['3.000000', false, '300000.000'], ['1.000000', true, '0.000']], $this->lines($invoice), 'Recalculated, never doubled');
        $this->assertSame('300000.000', (string) $invoice->grand_total);
    }

    public function test_the_best_rule_wins_and_a_typed_discount_is_kept(): void
    {
        $this->rule(['title' => '10% off Bosch', 'apply_on' => 'Brand', 'brand_id' => $this->bosch, 'discount_percentage' => '10']);
        $this->rule(['title' => 'Commercial price', 'apply_on' => 'All Items', 'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id'),
            'rule_type' => 'Fixed Rate', 'fixed_rate' => '80000', 'priority' => 5]);

        $this->assertSame('80000.000', (string) $this->line($this->invoice([['item_id' => $this->drill, 'qty' => '1']]))->rate, 'Higher priority wins over the more specific rule');

        $typed = $this->line($this->invoice([['item_id' => $this->drill, 'qty' => '1', 'discount_percentage' => '5']]));
        $this->assertSame(['95000.000', '20.000000000'], [(string) $typed->rate, (string) $typed->rule_discount], 'The user\'s own discount is kept');
    }

    public function test_a_rule_discount_needs_no_manager_pin_but_more_on_top_does(): void
    {
        $this->rule(['title' => '10% off Bosch', 'apply_on' => 'Brand', 'brand_id' => $this->bosch, 'discount_percentage' => '10']);
        $roles = app(RoleManager::class);
        $role = $roles->create('Cashier');
        $roles->setControls($role, '5', false);
        $cashier = app(UserManager::class)->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']);
        $cashier->roles()->attach($role);

        $this->assertSame([], app(Approvals::class)->needed($this->invoice([['item_id' => $this->drill, 'qty' => '1']]), $cashier));
        $this->assertCount(1, app(Approvals::class)->needed($this->invoice([['item_id' => $this->drill, 'qty' => '1', 'discount_percentage' => '20']]), $cashier), '10% on top is over the 5% limit');
    }

    public function test_free_items_copied_from_an_order_stay_linked(): void
    {
        $this->rule(['title' => 'Buy 2 get 1', 'apply_on' => 'Item', 'item_id' => $this->drill, 'rule_type' => 'Free Item', 'min_qty' => '2', 'free_qty' => '1']);
        $order = $this->documents->submit($this->documents->create(DocType::named('sales_order'), ['customer_id' => $this->customer,
            'items' => [['item_id' => $this->drill, 'qty' => '2']]], $this->admin), $this->admin);

        $invoice = app(SellingChain::class)->make($order, 'sales_invoice', $this->admin, fn ($r) => SellingChain::left($r, 'billed_qty'));

        $this->assertSame([['2.000000', false, '200000.000'], ['1.000000', true, '0.000']], $this->lines($invoice));
        $this->assertSame(2, $this->documents->rows($invoice, 'items')->whereNotNull('so_detail_id')->count());
    }

    public function test_rules_are_checked(): void
    {
        try {
            $this->rule(['title' => 'Broken', 'apply_on' => 'Brand', 'rule_type' => 'Free Item']);
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertSame(['brand_id', 'min_qty', 'free_qty'], array_keys($e->errors()));
        }
    }

    private function rule(array $values): void
    {
        $this->documents->create(DocType::named('pricing_rule'), $values + ['company_id' => $this->company->id, 'applies_to' => 'Selling', 'rule_type' => 'Discount %'], $this->admin);
    }

    private function invoice(array $items, array $extra = []): Document
    {
        return $this->documents->create(DocType::named('sales_invoice'), $extra + ['customer_id' => $this->customer, 'items' => $items], $this->admin);
    }

    private function line(Document $invoice): Document
    {
        return $this->documents->rows($invoice, 'items')->first();
    }

    private function lines(Document $invoice): array
    {
        return $this->documents->rows($invoice, 'items')->map(fn ($r) => [bcadd((string) $r->qty, '0', 6), (bool) $r->is_free_item, (string) $r->amount])->all();
    }
}

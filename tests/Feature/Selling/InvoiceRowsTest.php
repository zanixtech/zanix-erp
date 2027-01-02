<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Permissions\RoleManager;
use App\Permissions\UserManager;
use App\Printing\PrintRenderer;
use App\Selling\Approvals;
use App\Selling\SellingChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/** An invoice's lines: the price shows as soon as the item is chosen, why there is none, and a discount as an amount (Aga, 2026-12-31). */
class InvoiceRowsTest extends MetadataTestCase
{
    private const URL = 'http://acme.zanix.test/next/d/';

    private DocumentService $documents;

    private int $customer;

    private int $item;

    private int $piece;

    private int $box;

    private int $selling;

    private int $buying;

    protected function setUp(): void
    {
        parent::setUp();

        $this->documents = app(DocumentService::class);
        $this->customer = $this->documents->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
        $this->piece = (int) DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $this->box = (int) DB::table('uoms')->where('uom_name', 'Box')->value('id');
        $this->selling = (int) DB::table('price_lists')->where('price_list_name', 'Standard Selling')->value('id');
        $this->buying = (int) DB::table('price_lists')->where('price_list_name', 'Standard Buying')->value('id');
        $this->item = $this->documents->create(DocType::named('item'), ['name' => 'MEAPI', 'item_name' => 'Meapi', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => $this->piece,
            'uoms' => [['uom_id' => $this->box, 'conversion_factor' => '10']]], $this->admin)->id;
        $this->actingAs($this->admin);
    }

    public function test_a_new_price_starts_on_the_selling_list(): void
    {
        $values = fn (string $query = '') => $this->withoutVite()->get(self::URL.'item_price/new'.$query)->assertOk()->inertiaProps('values');

        $this->assertSame($this->selling, (int) $values()['price_list_id']);
        $this->assertSame($this->buying, (int) $values("?price_list_id={$this->buying}")['price_list_id'], 'A list asked for wins');
    }

    public function test_the_unit_and_price_show_on_the_line_before_saving(): void
    {
        $this->price($this->selling, '1200');

        $answer = $this->calculate([['item_id' => $this->item, 'qty' => '2']]);
        $row = $answer['values']['items'][0];
        $this->assertSame([$this->piece, '1200.000', '2400.000'], [(int) $row['uom_id'], $row['rate'], $row['amount']]);
        $this->assertEqualsCanonicalizing(['uom_id', 'rate', 'discount_percentage'], $answer['rowFills']['items']);
        $this->assertSame([], $answer['hints']);

        $this->assertSame('12000.000', $this->calculate([['item_id' => $this->item, 'qty' => '1', 'uom_id' => $this->box]])['values']['items'][0]['rate'], 'A box is ten pieces');
        $this->assertSame('900', $this->calculate([['item_id' => $this->item, 'qty' => '1', 'rate' => '900']])['values']['items'][0]['rate'], 'The user\'s own rate is kept');
    }

    public function test_a_rules_discount_shows_on_the_line_before_saving(): void
    {
        $this->price($this->selling, '1000');
        $this->rule('10');

        $row = $this->calculate([['item_id' => $this->item, 'qty' => '1']])['values']['items'][0];
        $this->assertSame([0, '900.000'], [bccomp('10', (string) $row['discount_percentage'], 9), $row['rate']]);
    }

    public function test_an_empty_rate_says_why(): void
    {
        $hint = fn (array $row = [], array $extra = []) => $this->calculate([$row + ['item_id' => $this->item, 'qty' => '1']], $extra)['hints']['items'][0]['rate'] ?? null;

        $this->assertSame('Meapi has no price in Standard Selling. Type the rate, or add its price under Item Price.', $hint());
        $this->assertNull($hint(['rate' => '500']), 'Nothing to say about a typed rate');

        $this->price($this->buying, '1200');
        $this->assertSame('Meapi has no price in Standard Selling. It has one in Standard Buying. Type the rate, or add its price to Standard Selling.', $hint());

        $later = now()->addDays(5)->toDateString();
        $this->price($this->selling, '1300', ['valid_from' => $later]);
        $this->assertSame("The price of Meapi in Standard Selling only starts on {$later}. Type the rate, or change the date of that price.", $hint());
        $this->assertNull($hint([], ['posting_date' => $later]));
    }

    public function test_a_price_for_another_unit_or_currency_says_so(): void
    {
        $this->price($this->selling, '9000', ['uom_id' => $this->box]);
        $this->assertSame('Meapi has no price per Piece in Standard Selling. Type the rate, or add that price under Item Price.',
            $this->calculate([['item_id' => $this->item, 'qty' => '1']])['hints']['items'][0]['rate'] ?? null);

        $this->price($this->selling, '1000');
        DB::table('currency_exchanges')->delete();
        $usd = (int) DB::table('currencies')->where('code', 'USD')->value('id');
        $this->assertStringContainsString('there is no exchange rate from IQD to USD',
            $this->calculate([['item_id' => $this->item, 'qty' => '1']], ['currency_id' => $usd])['hints']['items'][0]['rate'] ?? '');
    }

    public function test_a_line_without_a_price_is_refused_with_the_reason(): void
    {
        $this->price($this->buying, '1200');
        $draft = $this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '1']]);

        $this->assertSame('Row 1: Meapi has no price in Standard Selling. It has one in Standard Buying. Type the rate, or add its price to Standard Selling.',
            $this->refused(fn () => $this->documents->submit($draft, $this->admin), 'items.0.rate'));

        $this->price($this->selling, '1500');
        $this->assertSame('Row 1: Meapi has a price in Standard Selling now. Save again to use it, or type the rate.',
            $this->refused(fn () => $this->documents->submit($draft->refresh(), $this->admin), 'items.0.rate'));
    }

    public function test_a_discount_amount_comes_off_the_rows_total(): void
    {
        $this->price($this->selling, '1200');

        $invoice = $this->documents->submit($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '3', 'discount_amount' => '600']]), $this->admin);
        $row = $this->line($invoice);
        $this->assertSame(['600.000', '1000.000', '3000.000', null], [$row->discount_amount, $row->rate, $row->amount, $row->discount_percentage]);
        $this->assertSame('3000.000', $invoice->refresh()->grand_total);

        $html = app(PrintRenderer::class)->html($invoice, null, 'en');
        foreach (['Price List Rate', 'Discount Amount', '1,200', '600', '1,000', '3,000'] as $text) {
            $this->assertStringContainsString($text, $html, "Prints {$text}");
        }

        $box = $this->line($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '1', 'uom_id' => $this->box, 'discount_amount' => '200']]));
        $this->assertSame('11800.000', $box->rate, 'Off the row');
        $this->assertNull($this->line($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '1', 'discount_amount' => '0']]))->discount_amount, 'Nothing off is no discount');
    }

    public function test_a_row_is_exactly_its_total_less_the_discount_and_so_is_its_return(): void
    {
        $this->price($this->selling, '2500');
        $row = $this->line($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '10', 'discount_amount' => '7500']]));
        $this->assertSame(['17500.000', '1750.000'], [$row->amount, $row->rate]);

        // 7,500 less 500 in three is 2,333.333 each: the row is still 7,000.
        $invoice = $this->documents->submit($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '3', 'discount_amount' => '500']]), $this->admin)->refresh();
        $this->assertSame(['7000.000', '2333.333', '7000.000'], [$this->line($invoice)->amount, $this->line($invoice)->rate, $invoice->grand_total]);

        $back = fn (string $qty) => $this->create('sales_return', [['item_id' => $this->item, 'qty' => $qty, 'invoice_detail_id' => $this->line($invoice)->id]], ['return_against_id' => $invoice->id])->grand_total;
        $this->assertSame(['7000.000', '2333.333', '4666.667'], [$back('3'), $back('1'), $back('2')]);

        // Returned one by one, nothing is left owed.
        $amounts = [];
        foreach ([1, 2, 3] as $n) {
            $return = $this->documents->submit($this->create('sales_return', [['item_id' => $this->item, 'qty' => '1', 'invoice_detail_id' => $this->line($invoice)->id]], ['return_against_id' => $invoice->id]), $this->admin);
            $amounts[] = $return->refresh()->grand_total;
        }
        $this->assertSame(['2333.333', '2333.334', '2333.333'], $amounts);
        $this->assertSame('0.000', $invoice->refresh()->outstanding_amount);
    }

    public function test_amounts_saved_per_unit_become_the_same_discount_off_the_row(): void
    {
        $this->price($this->selling, '1200');
        $invoice = $this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '3', 'discount_amount' => '600']]);
        DB::table('sales_invoice_items')->where('parent_id', $invoice->id)->update(['discount_amount' => '200']); // as it was saved before

        (require database_path('migrations/tenant/2027_01_08_000001_take_line_discount_amounts_off_the_row_total.php'))->up();

        $this->assertSame(['600.000', '3000.000'], [$this->line($invoice)->discount_amount, $this->line($this->documents->update($invoice, ['remarks' => 'x'], $this->admin))->amount]);
    }

    public function test_a_discount_amount_works_on_every_selling_and_buying_document(): void
    {
        $this->price($this->selling, '1200');
        $this->price($this->buying, '1200');
        $supplier = $this->documents->create(DocType::named('supplier'), ['name' => 'S-ALI', 'supplier_name' => 'Ali Trading',
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;

        foreach (['quotation', 'sales_order', 'delivery_note', 'sales_invoice', 'purchase_order', 'purchase_receipt', 'purchase_invoice'] as $type) {
            $party = str_starts_with($type, 'purchase') ? ['supplier_id' => $supplier] : ['customer_id' => $this->customer];
            $account = $type === 'purchase_invoice' ? ['expense_account_id' => DB::table('accounts')->where(['root_type' => 'Expense', 'is_group' => false, 'company_id' => $this->company->id])->value('id')] : [];
            $this->assertSame('1000.000', $this->line($this->create($type, [['item_id' => $this->item, 'qty' => '1', 'discount_amount' => '200'] + $account], $party))->rate, $type);
        }
    }

    public function test_a_wrong_discount_amount_is_refused(): void
    {
        $refuse = fn (array $row) => $this->refused(fn () => $this->create('sales_invoice', [$row + ['item_id' => $this->item, 'qty' => '1']]), 'items.0.discount_amount');

        $this->assertStringContainsString('has no price in the price list to take the discount off', $refuse(['discount_amount' => '100', 'rate' => '900']), 'Never ignored without a word');
        $this->price($this->selling, '1200');
        $this->assertSame('Row 1: the discount is more than the row\'s total (2,400).', $refuse(['qty' => '2', 'discount_amount' => '2500']));
        $this->assertSame('Row 1: the discount can\'t be negative.', $refuse(['discount_amount' => '-5']));
        $this->assertSame('Row 1: give the discount as a percentage or as an amount, not both.', $refuse(['discount_amount' => '100', 'discount_percentage' => '5']));
    }

    public function test_the_users_amount_takes_the_place_of_a_rules_discount(): void
    {
        $this->price($this->selling, '1000');
        $this->rule('10');
        $draft = $this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '1']]);
        $row = $this->line($draft);
        $this->assertSame('900.000', $row->rate);

        $draft = $this->documents->update($draft, ['items' => [['id' => $row->id, 'discount_amount' => '250']]], $this->admin);
        $row = $this->line($draft);
        $this->assertSame(['750.000', '250.000', null], [$row->rate, $row->discount_amount, $row->discount_percentage]);
        $this->assertSame(0, bccomp('10', (string) $row->rule_discount, 9), 'The rule\'s own part still needs no approval');
    }

    public function test_a_discount_amount_counts_against_the_roles_limit(): void
    {
        $this->price($this->selling, '1000');
        $roles = app(RoleManager::class);
        $role = $roles->create('Cashier');
        $roles->setControls($role, '10', false);
        $cashier = app(UserManager::class)->create(['name' => 'Cashier', 'email' => 'cashier@acme.test', 'password' => 'secret-secret-1']);
        $cashier->roles()->attach($role);
        $needed = fn (string $amount) => app(Approvals::class)->needed($this->create('sales_invoice', [['item_id' => $this->item, 'qty' => '1', 'discount_amount' => $amount]]), $cashier);

        $this->assertSame([], $needed('100'));
        $this->assertSame(['Row 1: a 15% discount is more than your 10% limit.'], $needed('150'));
    }

    public function test_a_discount_amount_is_carried_to_the_next_document_once(): void
    {
        $this->price($this->selling, '1200');
        $order = $this->documents->submit($this->create('sales_order', [['item_id' => $this->item, 'qty' => '2', 'discount_amount' => '400']]), $this->admin);
        $make = fn (?string $qty = null) => $this->line(app(SellingChain::class)->make($order->refresh(), 'sales_invoice', $this->admin, fn ($r) => $qty ?? (string) $r->qty));

        $row = $make();
        $this->assertSame(['400.000', '1000.000', '2000.000'], [$row->discount_amount, $row->rate, $row->amount]);
        $half = $make('1');
        $this->assertSame(['200.000', '1000.000'], [$half->discount_amount, $half->amount], 'Half billed: half the discount');

        DB::table('item_prices')->delete();
        $row = $make();
        $this->assertSame([null, '1000.000'], [$row->discount_amount, $row->rate], 'With its price gone, the line keeps the agreed rate');
    }

    public function test_the_row_table_is_short_and_knows_what_replaces_what(): void
    {
        $items = collect($this->withoutVite()->get(self::URL.'sales_invoice/new')->assertOk()->inertiaProps('layout'))
            ->flatMap(fn (array $tab) => collect($tab['sections'])->flatMap(fn (array $section) => collect($section['columns'])->flatten(1)))->firstWhere('name', 'items');

        $this->assertSame(['Item', 'Qty', 'Unit', 'Discount (%)', 'Discount Amount', 'Rate', 'Amount', 'Batch'], array_column($items['columns'], 'label'));
        $this->assertSame(['discount_amount' => null, 'rate' => 'price_list_rate'], $items['clears']['discount_percentage']);
        $this->assertSame(['discount_percentage' => null, 'discount_amount' => null], $items['clears']['rate']);
    }

    private function price(int $list, string $rate, array $extra = []): void
    {
        $this->documents->create(DocType::named('item_price'), $extra + ['item_id' => $this->item, 'price_list_id' => $list, 'price_list_rate' => $rate], $this->admin);
    }

    private function rule(string $percent): void
    {
        $this->documents->create(DocType::named('pricing_rule'), ['title' => 'Offer', 'company_id' => $this->company->id, 'applies_to' => 'Selling', 'apply_on' => 'All Items',
            'rule_type' => 'Discount %', 'discount_percentage' => $percent], $this->admin);
    }

    private function create(string $type, array $items, array $party = []): Document
    {
        return $this->documents->create(DocType::named($type), ($party ?: ['customer_id' => $this->customer]) + ['items' => $items], $this->admin);
    }

    private function line(Document $document): Document
    {
        return $this->documents->rows($document, 'items')->first();
    }

    private function calculate(array $items, array $extra = []): array
    {
        return $this->postJson(self::URL.'sales_invoice/calculate', ['values' => $extra + ['customer_id' => $this->customer, 'company_id' => $this->company->id,
            'posting_date' => now()->toDateString(), 'items' => $items]])->assertOk()->json();
    }

    private function refused(callable $do, string $field): string
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return $e->errors()[$field][0] ?? 'Other errors: '.json_encode($e->errors());
        }
        $this->fail('Not refused');
    }
}

<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Metadata\FormAction;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Selling\Controllers\PaymentEntryController;
use App\Selling\Controllers\PurchaseInvoiceController;
use App\Selling\Credits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/**
 * Supplier accounts per territory (spec §6.3, Hunar, 2026-12-23): two shops in one
 * company (Jaffhome Newroz and Jaffhome Classic) keep their supplier debts apart.
 */
class SupplierTerritoryAccountsTest extends MetadataTestCase
{
    private DocumentService $documents;

    private int $newroz;

    private int $newrozZone;

    private int $classic;

    private int $newrozCreditors;

    private int $classicCreditors;

    private int $main;

    private int $fan;

    private int $supplier;

    private int $newrozExpenses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documents = app(DocumentService::class);

        $this->newrozCreditors = $this->account('2111', 'Newroz Creditors', '2110', 'Liability');
        $this->classicCreditors = $this->account('2112', 'Classic Creditors', '2110', 'Liability');
        $this->newrozExpenses = $this->account('5301', 'Newroz Expenses', '5300', 'Expense');
        $this->newroz = $this->territory('Newroz', true, [['company_id' => $this->company->id, 'payable_account_id' => $this->newrozCreditors, 'expense_account_id' => $this->newrozExpenses]]);
        $this->newrozZone = $this->territory('Newroz Upstairs', false, [], $this->newroz);
        $this->classic = $this->territory('Classic', false, [['company_id' => $this->company->id, 'payable_account_id' => $this->classicCreditors]]);
        $this->main = (int) DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id');

        $this->fan = $this->documents->create(DocType::named('item'), ['name' => 'FAN', 'item_name' => 'Ceiling fan',
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Products')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Piece')->value('id')], $this->admin)->id;
        $this->supplier = $this->supplier('S-ALI', $this->newroz);
    }

    public function test_a_purchase_posts_what_is_owed_to_its_territorys_payable_account(): void
    {
        $invoice = $this->buy($this->supplier);
        $this->assertSame([$this->newroz, $this->newrozCreditors], [(int) $invoice->territory_id, (int) $invoice->payable_account_id], 'The supplier\'s territory, and its account');
        $this->assertSame(['1140' => ['400000.000', '0.000'], '2111' => ['0.000', '400000.000']], $this->gl($invoice));

        $forClassic = $this->buy($this->supplier, ['territory_id' => $this->classic]);
        $this->assertSame([$this->classic, $this->classicCreditors], [(int) $forClassic->territory_id, (int) $forClassic->payable_account_id], 'A supplier serving both shops: the territory chosen on the invoice');
        $this->assertSame(['0.000', '400000.000'], $this->gl($forClassic)['2112']);
    }

    public function test_a_territory_without_a_payable_account_uses_the_one_above_then_the_companys(): void
    {
        $this->assertSame($this->newrozCreditors, (int) $this->buy($this->supplier('S-UP', $this->newrozZone))->payable_account_id, 'A zone without a row: Newroz\'s');

        $erbil = $this->territory('Erbil', false, [['company_id' => $this->company->id]]);
        $this->assertSame(['0.000', '400000.000'], $this->gl($this->buy($this->supplier('S-ERB', $erbil)))['2110'], 'A row without a payable account: the company\'s');
        $this->assertSame(['0.000', '400000.000'], $this->gl($this->buy($this->supplier('S-NONE')))['2110'], 'No territory: the company\'s');
    }

    public function test_choosing_the_supplier_or_the_territory_shows_the_payable_account_at_once(): void
    {
        $controller = app(PurchaseInvoiceController::class);
        $context = ['company_id' => (string) $this->company->id];

        $this->assertSame(['payable_account_id' => $this->newrozCreditors], $controller->defaultsFor('supplier_id', $this->supplier, $context));
        $this->assertSame(['payable_account_id' => $this->classicCreditors], $controller->defaultsFor('territory_id', $this->classic, $context));
    }

    public function test_paying_the_supplier_settles_from_the_account_their_invoices_were_posted_to(): void
    {
        $invoice = $this->buy($this->supplier);
        $payment = $this->pay(['references' => [['reference_name' => $invoice->name]]], '400000');

        $this->assertSame([$this->newroz, $this->newrozCreditors], [(int) $payment->territory_id, (int) $payment->payable_account_id]);
        $this->assertSame(['400000.000', '0.000'], $this->gl($payment)['2111']);
        $this->assertSame(['0.000', 'Paid'], [(string) $invoice->refresh()->outstanding_amount, $invoice->status]);
        $this->assertSame('0.000', $this->balance($this->newrozCreditors), 'Newroz owes the supplier nothing now');

        // Even after the supplier moves to the other shop, an old invoice is paid from the account it was posted to.
        $older = $this->buy($this->supplier);
        $this->documents->update(DocType::named('supplier')->newDocumentQuery()->find($this->supplier), ['territory_id' => $this->classic], $this->admin);
        $this->assertSame(['100000.000', '0.000'], $this->gl($this->pay(['references' => [['reference_name' => $older->name, 'allocated_amount' => '100000']]], '100000'))['2111']);
    }

    public function test_one_payment_pays_one_territorys_invoices(): void
    {
        $newroz = $this->buy($this->supplier);
        $classic = $this->buy($this->supplier, ['territory_id' => $this->classic]);

        try {
            $this->pay(['references' => [['reference_name' => $newroz->name], ['reference_name' => $classic->name]]], '800000');
            $this->fail('Paid two shops\' invoices from one account');
        } catch (ValidationException $e) {
            $this->assertSame([__('Row :n: :name is owed in :account, but this payment pays from :other (the first invoice\'s). Pay each territory\'s invoices with a payment of their own.', [
                'n' => 2, 'name' => $classic->name, 'account' => 'Classic Creditors', 'other' => 'Newroz Creditors'])], $e->errors()['references.1.reference_name']);
        }
    }

    public function test_an_advance_stays_with_its_territory(): void
    {
        // Paid on account for Classic: from Classic's payable account, and only used on Classic's invoices.
        $advance = $this->pay(['territory_id' => $this->classic], '50000');
        $this->assertSame([$this->classicCreditors, ['50000.000', '0.000']], [(int) $advance->payable_account_id, $this->gl($advance)['2112']]);

        $newroz = $this->buy($this->supplier);
        try {
            app(Credits::class)->apply($newroz);
            $this->fail('Classic\'s advance was used on a Newroz invoice');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('no advance or credit left', $e->errors()['docstatus'][0]);
        }

        $classic = $this->buy($this->supplier, ['territory_id' => $this->classic]);
        app(Credits::class)->apply($classic);
        $this->assertSame(['400000.000', '350000.000'], [(string) $newroz->refresh()->outstanding_amount, (string) $classic->refresh()->outstanding_amount]);
    }

    public function test_auto_allocate_takes_only_the_payments_territorys_invoices(): void
    {
        $this->buy($this->supplier);
        $classic = $this->buy($this->supplier, ['territory_id' => $this->classic]);

        $action = collect(app(PaymentEntryController::class)->tableActions()['references'])->first(fn (FormAction $a) => $a->name === 'autoAllocate');
        $answer = ($action->handler)(['payment_type' => 'Pay', 'supplier_id' => $this->supplier, 'territory_id' => $this->classic, 'company_id' => $this->company->id,
            'posting_date' => now()->toDateString(), 'lines' => [['payment_method_id' => $this->cash(), 'amount' => '900000']]], $this->admin);

        $this->assertSame([$classic->name], array_column($answer['values']['references'], 'reference_name'), 'Newroz\'s invoice is left for a payment of its own');
    }

    public function test_a_purchase_return_comes_off_its_invoices_account(): void
    {
        $invoice = $this->buy($this->supplier);
        $this->documents->update(DocType::named('supplier')->newDocumentQuery()->find($this->supplier), ['territory_id' => $this->classic], $this->admin);

        $draft = app(PurchaseInvoiceController::class)->makeReturn(DocType::named('purchase_invoice')->newDocumentQuery()->find($invoice->id), $this->admin);
        $row = $this->documents->rows($draft, 'items')->first();
        $return = $this->documents->submit($this->documents->update($draft, ['items' => [['id' => $row->id, 'item_id' => $this->fan, 'qty' => '3']]], $this->admin), $this->admin);

        $this->assertSame([$this->newroz, $this->newrozCreditors], [(int) $return->territory_id, (int) $return->payable_account_id], 'The invoice\'s, not the supplier\'s new territory');
        $this->assertSame(['120000.000', '0.000'], $this->gl($return)['2111']);
        $this->assertSame('280000.000', $this->balance($this->newrozCreditors, true));
    }

    public function test_a_purchase_line_without_an_account_takes_the_territorys_expense_account(): void
    {
        $group = DB::table('item_groups')->where('item_group_name', 'Products')->value('id');
        $uom = DB::table('uoms')->where('uom_name', 'Piece')->value('id');
        $cleaning = $this->documents->create(DocType::named('item'), ['name' => 'CLEAN', 'item_name' => 'Cleaning', 'is_stock_item' => false, 'item_group_id' => $group, 'stock_uom_id' => $uom], $this->admin)->id;
        $rent = $this->documents->create(DocType::named('item'), ['name' => 'RENT', 'item_name' => 'Rent', 'is_stock_item' => false, 'item_group_id' => $group, 'stock_uom_id' => $uom,
            'item_defaults' => [['company_id' => $this->company->id, 'expense_account_id' => $this->id('5300')]]], $this->admin)->id;
        $lines = fn (Document $invoice) => $this->documents->rows($invoice, 'items')->map(fn ($r) => (int) $r->expense_account_id)->all();

        $invoice = $this->buy($this->supplier, ['items' => [
            ['item_id' => $cleaning, 'qty' => '1', 'rate' => '5000'], // nothing chosen: Newroz's
            ['item_id' => $rent, 'qty' => '1', 'rate' => '7000'], // the item's own
            ['item_id' => $cleaning, 'qty' => '1', 'rate' => '3000', 'expense_account_id' => $this->id('5400')], // the line's own
            ['item_id' => $this->fan, 'qty' => '1', 'rate' => '40000'], // a stock item: to stock
        ]]);
        $this->assertSame([$this->newrozExpenses, $this->id('5300'), $this->id('5400'), $this->id('1140')], $lines($invoice));
        $this->assertSame(['5000.000', '0.000'], $this->gl($invoice)['5301']);

        $upstairs = $this->buy($this->supplier('S-UP', $this->newrozZone), ['items' => [['item_id' => $cleaning, 'qty' => '1', 'rate' => '5000']]]);
        $this->assertSame([$this->newrozExpenses], $lines($upstairs), 'A zone without a row: Newroz\'s');

        try {
            $this->buy($this->supplier, ['territory_id' => $this->classic, 'items' => [['item_id' => $cleaning, 'qty' => '1', 'rate' => '5000']]]);
            $this->fail('Classic has no expense account, nor the item');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items.0.expense_account_id', $e->errors());
        }
    }

    private function buy(int $supplier, array $extra = []): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('purchase_invoice'), $extra + ['supplier_id' => $supplier, 'company_id' => $this->company->id,
            'set_warehouse_id' => $this->main, 'items' => [['item_id' => $this->fan, 'qty' => '10', 'rate' => '40000']]], $this->admin), $this->admin)->refresh();
    }

    private function pay(array $extra, string $amount): Document
    {
        return $this->documents->submit($this->documents->create(DocType::named('payment_entry'), $extra + ['payment_type' => 'Pay', 'supplier_id' => $this->supplier,
            'company_id' => $this->company->id, 'lines' => [['payment_method_id' => $this->cash(), 'amount' => $amount]]], $this->admin), $this->admin)->refresh();
    }

    private function cash(): int
    {
        return (int) DB::table('payment_methods')->where('method_name', 'Cash')->value('id');
    }

    private function supplier(string $code, ?int $territory = null): int
    {
        return $this->documents->create(DocType::named('supplier'), ['name' => $code, 'supplier_name' => "{$code} Trading", 'territory_id' => $territory,
            'supplier_group_id' => DB::table('supplier_groups')->where('supplier_group_name', 'Local')->value('id')], $this->admin)->id;
    }

    private function territory(string $name, bool $group, array $accounts, ?int $parent = null): int
    {
        return $this->documents->create(DocType::named('territory'), ['territory_name' => $name, 'is_group' => $group, 'parent_territory_id' => $parent, 'accounts' => $accounts], $this->admin)->id;
    }

    private function account(string $number, string $name, string $sibling, string $root): int
    {
        return $this->documents->create(DocType::named('account'), ['account_name' => $name, 'account_number' => $number, 'company_id' => $this->company->id,
            'parent_account_id' => Account::query()->find($this->id($sibling))->parent_account_id, 'root_type' => $root], $this->admin)->id;
    }

    private function id(string $number): int
    {
        return (int) Account::query()->where(['company_id' => $this->company->id, 'account_number' => $number])->value('id');
    }

    /** Debit less credit (credit less debit with $credit). */
    private function balance(int $account, bool $credit = false): string
    {
        $row = GlEntry::query()->where(['account_id' => $account, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit), 0) as d, coalesce(sum(credit), 0) as c')->first();

        return $credit ? bcsub((string) $row->c, (string) $row->d, 3) : bcsub((string) $row->d, (string) $row->c, 3);
    }

    /** @return array<string, array{0: string, 1: string}> account number => [debit, credit] */
    private function gl(Document $voucher): array
    {
        return GlEntry::query()->join('accounts', 'accounts.id', '=', 'gl_entries.account_id')
            ->where(['voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->id, 'is_cancelled' => false])
            ->groupBy('accounts.account_number')->orderBy('accounts.account_number')->selectRaw('accounts.account_number, sum(debit) as debit, sum(credit) as credit')->get()
            ->mapWithKeys(fn ($r) => [$r->account_number => [bcadd((string) $r->debit, '0', 3), bcadd((string) $r->credit, '0', 3)]])->all();
    }
}

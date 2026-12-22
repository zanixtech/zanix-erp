<?php

namespace Tests\Feature\Selling;

use App\Metadata\DocumentService;
use App\Metadata\FormAction;
use App\Models\DocType;
use App\Models\Document;
use App\Models\GlEntry;
use App\Reports\Selling\CustomerStatementReport;
use App\Selling\Controllers\PaymentEntryController;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Metadata\MetadataTestCase;

/**
 * Payment on account (spec §6.3): a customer pays a lump sum towards what they owe, which goes
 * to their oldest invoices first; what is left stays their credit, to use on invoices later.
 */
class PaymentOnAccountTest extends MetadataTestCase
{
    private const LINKS = 'http://acme.zanix.test/next/d/payment_entry/links/reference_name?table=references';

    private DocumentService $documents;

    private int $customer;

    private int $service;

    private int $cash;

    protected function setUp(): void
    {
        parent::setUp();
        // Mid-year, so every date here falls in the company's fiscal year whatever the real date is.
        $this->travelTo(now()->startOfYear()->addMonths(6));

        $this->documents = app(DocumentService::class);
        $this->customer = $this->customer('C-JAFF', 'Jaff Home');
        $this->service = $this->documents->create(DocType::named('item'), ['name' => 'INSTALL', 'item_name' => 'Installation', 'is_stock_item' => false,
            'item_group_id' => DB::table('item_groups')->where('item_group_name', 'Services')->value('id'), 'stock_uom_id' => DB::table('uoms')->where('uom_name', 'Hour')->value('id')], $this->admin)->id;
        $this->cash = (int) DB::table('payment_methods')->where(['company_id' => $this->company->id, 'method_name' => 'Cash'])->value('id');
    }

    public function test_a_lump_sum_pays_the_oldest_invoices_first_and_a_later_payment_clears_the_rest(): void
    {
        [$a, $b, $c, $d] = $this->fourInvoices();

        // 3,000 on account: Auto allocate shares it out, oldest first; the third is reached in part.
        $values = $this->form('3000');
        $answer = $this->autoAllocate($values);
        $this->assertSame([[$a->name, '1200'], [$b->name, '1000'], [$c->name, '800']], $this->rows($answer['values']['references']));
        $this->assertSame('Allocated to 3 invoices, oldest first.', $answer['message']);

        $payment = $this->documents->create(DocType::named('payment_entry'), ['references' => $answer['values']['references']] + $values, $this->admin);
        $this->assertSame(['5000.000', 4], [(string) $payment->party_outstanding, (int) $payment->open_invoices], 'What they owed before paying');
        $this->assertSame(['3000.000', '3000.000', '0.000'], [(string) $payment->total_paid, (string) $payment->total_allocated, (string) $payment->unallocated_amount]);
        $this->assertSame(['1200.000', '1000.000', '1500.000'], DB::table('payment_entry_references')->where('parent_id', $payment->id)->orderBy('idx')->pluck('invoice_total')->map(fn ($v) => (string) $v)->all());
        $this->documents->submit($payment, $this->admin);

        $this->assertSame([['Paid', '0.000'], ['Paid', '0.000'], ['Partly Paid', '700.000'], ['Unpaid', '1300.000']], $this->owed([$a, $b, $c, $d]));
        $this->assertSame('2000.000', $this->balance());

        // The rest, later: 2,000 clears both.
        $answer = $this->autoAllocate($this->form('2000'));
        $this->assertSame([[$c->name, '700'], [$d->name, '1300']], $this->rows($answer['values']['references']));
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => $answer['values']['references']] + $this->form('2000'), $this->admin), $this->admin);
        $this->assertSame([['Paid', '0.000'], ['Paid', '0.000'], ['Paid', '0.000'], ['Paid', '0.000']], $this->owed([$a, $b, $c, $d]));
        $this->assertSame('0.000', $this->balance());

        // The statement: the payment once, at its full amount, with the invoices it paid.
        $lines = collect(app(CustomerStatementReport::class)->run(['company_id' => $this->company->id, 'customer_id' => $this->customer,
            'from_date' => now()->startOfYear()->toDateString(), 'to_date' => now()->toDateString()], $this->admin)->rows)->where('voucher', $payment->name)->values();
        $this->assertCount(1, $lines);
        $this->assertSame('3000.000', $lines[0]['credit']);
        $this->assertStringContainsString("Invoices: {$a->name} (1,200), {$b->name} (1,000), {$c->name} (800)", (string) $lines[0]['remarks']);
    }

    public function test_paying_more_than_is_owed_leaves_the_rest_as_credit(): void
    {
        $invoice = $this->invoice('1000', 10);
        $answer = $this->autoAllocate($this->form('1500'));
        $this->assertSame([[$invoice->name, '1000']], $this->rows($answer['values']['references']));
        $this->assertSame('Allocated to 1 invoice, oldest first. 500 stays unallocated, as credit to use on invoices later.', $answer['message']);

        $payment = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => $answer['values']['references']] + $this->form('1500'), $this->admin), $this->admin);

        $this->assertSame('500.000', (string) $payment->refresh()->unallocated_amount);
        $this->assertSame([['Paid', '0.000']], $this->owed([$invoice]));
        $this->assertSame('-500.000', $this->balance(), 'The customer has 500 of credit');
    }

    public function test_money_saved_unallocated_is_used_on_invoices_later_without_posting_it_again_and_cancelling_gives_it_back(): void
    {
        [$a, $b] = [$this->invoice('1200', 40), $this->invoice('1000', 30)];
        $payment = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), $this->form('3000'), $this->admin), $this->admin)->refresh();
        $this->assertSame('3000.000', (string) $payment->unallocated_amount);
        $this->assertSame([['Unpaid', '1200.000'], ['Unpaid', '1000.000']], $this->owed([$a, $b]));
        $posted = GlEntry::query()->count();

        // "Allocate credit to invoices" on the payment: one record per invoice, nothing posted.
        $this->assertSame(['allocateCredit'], array_map(fn ($act) => $act->name, app(PaymentEntryController::class)->actions()));
        $this->actingAs($this->admin)->post("http://acme.zanix.test/next/d/payment_entry/{$payment->id}/actions/allocateCredit")->assertRedirect();

        $this->assertSame([['Paid', '0.000'], ['Paid', '0.000']], $this->owed([$a, $b]));
        $this->assertSame($posted, GlEntry::query()->count(), 'The money was posted once, when it was received');
        $this->assertSame([[$a->id, '1200.000'], [$b->id, '1000.000']], DB::table('credit_allocations')->where(['source_type' => 'payment_entry', 'source_id' => $payment->id])
            ->orderBy('id')->get()->map(fn ($r) => [(int) $r->parent_id, (string) $r->amount])->all());
        $this->assertSame('2200.000', (string) $payment->refresh()->advance_used);
        $this->assertSame('-800.000', $this->balance());

        // Cancelling the payment: the invoices owe it again.
        $this->documents->cancel($payment, $this->admin);
        $this->assertSame([['Unpaid', '1200.000'], ['Unpaid', '1000.000']], $this->owed([$a, $b]));
        $this->assertSame(0, DB::table('credit_allocations')->where(['source_type' => 'payment_entry', 'source_id' => $payment->id])->count());
        $this->assertSame('2200.000', $this->balance());
    }

    public function test_cancelling_a_payment_restores_every_invoice_and_the_balance(): void
    {
        [$a, $b, $c, $d] = $this->fourInvoices();
        $values = $this->form('3000');
        $payment = $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => $this->autoAllocate($values)['values']['references']] + $values, $this->admin), $this->admin);

        $this->documents->cancel($payment->refresh(), $this->admin);

        $this->assertSame([['Unpaid', '1200.000'], ['Unpaid', '1000.000'], ['Unpaid', '1500.000'], ['Unpaid', '1300.000']], $this->owed([$a, $b, $c, $d]));
        $this->assertSame('5000.000', $this->balance());
    }

    public function test_the_server_refuses_to_over_allocate(): void
    {
        [$a, $b] = [$this->invoice('1200', 40), $this->invoice('1000', 30)];

        $more = $this->refused([['reference_name' => $a->name, 'allocated_amount' => '1300']], '3000');
        $this->assertStringContainsString('only 1200.000 is outstanding', $more['references.0.allocated_amount'][0]);
        $zero = $this->refused([['reference_name' => $a->name, 'allocated_amount' => '0']], '3000');
        $this->assertArrayHasKey('references.0.allocated_amount', $zero);
        $total = $this->refused([['reference_name' => $a->name, 'allocated_amount' => '1200'], ['reference_name' => $b->name, 'allocated_amount' => '1000']], '2000');
        $this->assertStringContainsString('take 200.000 more than the payment', $total['references'][0]);

        // Paid meanwhile by someone else: the draft can't be submitted on the old figure.
        $draft = $this->documents->create(DocType::named('payment_entry'), ['references' => [['reference_name' => $a->name, 'allocated_amount' => '1200']]] + $this->form('1200'), $this->admin);
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => [['reference_name' => $a->name, 'allocated_amount' => '500']]] + $this->form('500'), $this->admin), $this->admin);
        try {
            $this->documents->submit($draft, $this->admin);
            $this->fail('The draft paid more than the invoice still owed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('only 700.000 is outstanding', collect($e->errors())->flatten()->first());
        }
        $this->assertSame([['Partly Paid', '700.000']], $this->owed([$a]));
    }

    public function test_the_invoice_field_lists_the_customers_open_invoices_as_soon_as_it_is_focused(): void
    {
        $this->withoutVite(); // CI's test job doesn't build the front end
        $this->actingAs($this->admin);
        $old = $this->invoice('1200', 40);
        $partly = $this->invoice('1000', 30);
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => [['reference_name' => $partly->name, 'allocated_amount' => '400']]] + $this->form('400'), $this->admin), $this->admin);
        $paid = $this->invoice('900', 20);
        $this->documents->submit($this->documents->create(DocType::named('payment_entry'), ['references' => [['reference_name' => $paid->name, 'allocated_amount' => '900']]] + $this->form('900'), $this->admin), $this->admin);
        $draft = $this->documents->create(DocType::named('sales_invoice'), ['customer_id' => $this->customer, 'posting_date' => now()->toDateString(), 'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => '50']]], $this->admin);
        $cancelled = $this->documents->cancel($this->invoice('60', 5), $this->admin);
        $other = $this->invoice('700', 10, $this->customer('C-ARAS', 'Aras Market'));
        $query = '&values[company_id]='.$this->company->id.'&values[payment_type]=Receive&values[customer_id]='.$this->customer;

        // Focused, nothing typed: the open ones, oldest first, with date, total, outstanding and currency.
        $options = $this->get(self::LINKS.$query)->assertOk()->json('options');
        $this->assertSame([$old->name, $partly->name], array_column($options, 'value'));
        $this->assertSame($old->name.' · '.$old->posting_date->toDateString().' · total 1,200 · outstanding 1,200 IQD', $options[0]['label']);
        $this->assertSame($partly->name.' · '.$partly->posting_date->toDateString().' · total 1,000 · outstanding 600 IQD', $options[1]['label']);
        $this->assertSame($old->name, $options[0]['display']);
        foreach ([$paid, $draft, $cancelled, $other] as $left) {
            $this->assertNotContains($left->name, array_column($options, 'value'));
        }

        // Already in another row: not offered twice. Typing narrows it.
        $this->assertSame([$partly->name], array_column($this->get(self::LINKS.$query.'&taken[]='.$old->name)->json('options'), 'value'));
        $this->assertSame([$partly->name], array_column($this->get(self::LINKS.$query.'&q='.substr($partly->name, -3))->json('options'), 'value'));

        // No customer yet; a customer with nothing owed; everything already chosen.
        $this->assertSame(['options' => [], 'empty' => 'Select a customer first.'], $this->get(self::LINKS.'&values[company_id]='.$this->company->id)->json());
        $nothing = $this->customer('C-NONE', 'Nothing Owed');
        $this->assertSame('This customer has nothing outstanding: no unpaid or partly paid invoices.',
            $this->get(self::LINKS.'&values[company_id]='.$this->company->id.'&values[customer_id]='.$nothing)->json('empty'));
        $this->assertSame('Every unpaid invoice of theirs is already in the table.', $this->get(self::LINKS.$query.'&taken[]='.$old->name.'&taken[]='.$partly->name)->json('empty'));

        // The form: a dropdown in every row, Auto allocate over the table, and a new customer clears the rows.
        $page = $this->get('http://acme.zanix.test/next/d/payment_entry/new')->assertOk()->viewData('page')['props'];
        $table = collect($page['layout'])->flatMap(fn ($t) => $t['sections'])->flatMap(fn ($s) => $s['columns'])->flatten(1)->firstWhere('name', 'references');
        $this->assertTrue(collect($table['columns'])->firstWhere('name', 'reference_name')['listed']);
        $this->assertSame([['name' => 'autoAllocate', 'label' => 'Auto allocate']], $table['actions']);
        $this->assertSame(['references'], ((array) $page['clears'])['customer_id']);

        // Choosing an invoice fills in its total, currency and outstanding as the form is typed.
        $answer = $this->postJson('http://acme.zanix.test/next/d/payment_entry/calculate', ['values' => $this->form('100') + ['references' => [['reference_name' => $partly->name]]]])->assertOk()->json('values.references.0');
        $this->assertSame(['1000.000', '600.000'], [$answer['invoice_total'], $answer['outstanding']]);
        $this->assertSame($this->company->default_currency_id, (int) $answer['currency_id']);

        // Auto allocate from the unsaved form; nothing is saved.
        $count = DB::table('payment_entries')->count();
        $this->postJson('http://acme.zanix.test/next/d/payment_entry/tables/references/autoAllocate', ['values' => $this->form('1500')])->assertOk()
            ->assertJsonPath('values.references.0.reference_name', $old->name)->assertJsonPath('values.references.1.allocated_amount', '300');
        $this->postJson('http://acme.zanix.test/next/d/payment_entry/tables/references/autoAllocate', ['values' => ['customer_id' => $this->customer] + $this->form('0')])
            ->assertStatus(422)->assertJsonPath('message', 'Enter the amount received under Money first: Auto allocate shares it out over the oldest invoices.');
        $this->assertSame($count, DB::table('payment_entries')->count());
    }

    /** @return list<Document> 1,200, 1,000, 1,500 and 1,300, oldest first. */
    private function fourInvoices(): array
    {
        return [$this->invoice('1200', 40), $this->invoice('1000', 30), $this->invoice('1500', 20), $this->invoice('1300', 10)];
    }

    private function invoice(string $rate, int $daysAgo, ?int $customer = null): Document
    {
        $date = now()->subDays($daysAgo)->toDateString();

        return $this->documents->submit($this->documents->create(DocType::named('sales_invoice'), [
            'customer_id' => $customer ?? $this->customer, 'posting_date' => $date, 'due_date' => $date,
            'items' => [['item_id' => $this->service, 'qty' => '1', 'rate' => $rate]],
        ], $this->admin), $this->admin)->refresh();
    }

    private function customer(string $name, string $title): int
    {
        return $this->documents->create(DocType::named('customer'), ['name' => $name, 'phone' => self::uniquePhone(), 'customer_name' => $title,
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $this->admin)->id;
    }

    /** @return array<string, mixed> a new payment's values as the form sends them: the customer and the money received */
    private function form(string $amount): array
    {
        return ['payment_type' => 'Receive', 'customer_id' => $this->customer, 'company_id' => $this->company->id, 'posting_date' => now()->toDateString(),
            'lines' => [['payment_method_id' => $this->cash, 'amount' => $amount]]];
    }

    /** @return array{values: array<string, mixed>, message: string} */
    private function autoAllocate(array $values): array
    {
        $action = collect(app(PaymentEntryController::class)->tableActions()['references'])->first(fn (FormAction $a) => $a->name === 'autoAllocate');

        return ($action->handler)($values, $this->admin);
    }

    /** @return list<array{0: string, 1: string}> */
    private function rows(array $references): array
    {
        return array_map(fn (array $r) => [$r['reference_name'], (string) $r['allocated_amount']], $references);
    }

    /** @return list<array{0: string, 1: string}> each invoice's status and what it still owes */
    private function owed(array $invoices): array
    {
        return array_map(fn (Document $i) => [(string) $i->refresh()->status, (string) $i->outstanding_amount], $invoices);
    }

    /** @return array<string, list<string>> */
    private function refused(array $references, string $amount): array
    {
        try {
            $this->documents->create(DocType::named('payment_entry'), ['references' => $references] + $this->form($amount), $this->admin);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Zanix saved it.');
    }

    private function balance(): string
    {
        $owed = GlEntry::query()->where(['party_type' => 'customer', 'party_id' => $this->customer, 'is_cancelled' => false])->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');

        return bcadd((string) $owed, '0', 3);
    }
}

<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentAction;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Notices\Notice;
use App\Printing\Money;
use App\Selling\Approvals;
use App\Selling\Loyalty;
use App\Selling\Referrals;
use App\Selling\SalesInvoiceScreen;
use App\Selling\SellingChain;
use App\Selling\StockOut;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales Invoice (spec §6.3): the sale and what the customer owes. With
 * "Update Stock" it also takes the goods out of stock and posts their cost
 * (a bundle takes its components); otherwise a Delivery Note does that.
 */
class SalesInvoiceController extends InvoiceController
{
    /** When what isn't paid now is due. */
    public const PAY_REST = ['In 7 days', 'In 30 days', 'On a date', 'In parts'];

    protected function kind(): string
    {
        return 'sales';
    }

    protected function partyField(): string
    {
        return 'customer_id';
    }

    protected function partyType(): string
    {
        return 'customer';
    }

    protected function accountField(): string
    {
        return 'income_account_id';
    }

    /** A sale from a sales van always takes the goods out of the van (spec §6.3). */
    public function prepare(array $data): array
    {
        if (filled($data['set_warehouse_id'] ?? null) && DB::table('warehouses')->where(['id' => $data['set_warehouse_id'], 'is_van' => true])->exists()) {
            $data['update_stock'] = true;
        }
        $approving = filled($data['approval_pin'] ?? null);
        $data = parent::prepare($this->whenTheRestIsDue($data));
        foreach ($data['items'] ?? [] as $i => $row) {
            if (! empty($row['is_given_free']) && filled($data['free_goods_account_id'] ?? null)) {
                $data['items'][$i]['expense_account_id'] = (int) $data['free_goods_account_id'];
            }
        }
        // The territory's warehouse is only known now: a van there takes the goods out too.
        if (empty($data['update_stock']) && filled($data['set_warehouse_id'] ?? null) && DB::table('warehouses')->where(['id' => $data['set_warehouse_id'], 'is_van' => true])->exists()) {
            $data['update_stock'] = true;
        }

        // Sales commission (spec §6.3): the customer's salesperson and their rate, unless the invoice says otherwise.
        if (blank($data['sales_person_id'] ?? null) && filled($data['customer_id'] ?? null)) {
            $data['sales_person_id'] = DB::table('customers')->where('id', $data['customer_id'])->value('sales_person_id');
        }
        $person = filled($data['sales_person_id'] ?? null) ? DB::table('sales_persons')->find($data['sales_person_id']) : null;
        if ($person && blank($data['commission_rate'] ?? null)) {
            $data['commission_rate'] = $person->commission_rate;
        }
        // Loyalty points (spec §6.3): what the customer has, and the value of those spent here.
        $loyalty = app(Loyalty::class);
        $program = $loyalty->program(filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null);
        $data['loyalty_balance'] = $program ? $loyalty->balance((int) $data['customer_id'], Carbon::parse($data['posting_date'] ?? now())->toDateString()) : null;
        $data['loyalty_amount'] = $program && (int) ($data['redeem_points'] ?? 0) > 0 ? bcmul((string) (int) $data['redeem_points'], (string) $program->point_value, 3) : '0.000';

        $data['total_commission'] = $person && Decimal::is($data['commission_rate'] ?? null)
            ? bcadd(bcdiv(bcmul(bcmul((string) ($data['net_total'] ?? '0'), (string) ($data['conversion_rate'] ?: '1'), 9), (string) $data['commission_rate'], 9), '100', 9), '0.0005', 3)
            : '0.000';

        // An approval is for the invoice the manager saw: change what it was given for and it is asked again.
        $seen = self::approvalKey($data);
        if ($approving) {
            $data['approved_for'] = $seen;
        } elseif (filled($data['approved_by_id'] ?? null) && filled($data['approved_for'] ?? null) && $data['approved_for'] !== $seen) {
            $data['approved_by_id'] = $data['approved_by'] = $data['approved_for'] = null;
        }

        return $data;
    }

    /** "In 7 days" is a due date that follows the invoice's date; "In parts" takes it from the last payment planned. */
    private function whenTheRestIsDue(array $data): array
    {
        $data['planned_payments'] = array_values($data['planned_payments'] ?? []);
        if (blank($data['pay_rest'] ?? null)) {
            $data['pay_rest'] = $data['planned_payments'] ? 'In parts' : null;
        }
        $days = ['In 7 days' => 7, 'In 30 days' => 30][$data['pay_rest'] ?? ''] ?? null;
        if ($days !== null) {
            $data['due_date'] = Carbon::parse($data['posting_date'] ?? now())->addDays($days)->toDateString();
        }
        if ($data['pay_rest'] === 'In parts') {
            $data['due_date'] = null;
        } elseif ($data['pay_rest'] !== null) {
            $data['planned_payments'] = [];
            $data['instalment_count'] = $data['instalment_start'] = $data['down_payment'] = null;
        }

        return $data;
    }

    /** What a manager's approval was given for: who buys, what at which price, and what stays owed. */
    public static function approvalKey(array $data): string
    {
        $number = fn (mixed $v) => Decimal::is($v) ? bcadd((string) $v, '0', 9) : '0.000000000';
        $lines = collect($data['items'] ?? [])->where(fn ($row) => empty($row['is_free_item']))->map(fn ($row) => [
            (int) ($row['item_id'] ?? 0), (int) ($row['uom_id'] ?? 0), $number($row['qty'] ?? null), $number($row['rate'] ?? null),
            (int) (($row['free_uom_id'] ?? null) ?: ($row['uom_id'] ?? 0)), $number($row['free_qty'] ?? null),
        ])->values()->all();
        $now = filled($data['paid_now_method_id'] ?? null) ? (filled($data['paid_now_amount'] ?? null) ? $number($data['paid_now_amount']) : 'all') : 'none';

        return hash('sha256', (string) json_encode([(int) ($data['customer_id'] ?? 0), (int) ($data['currency_id'] ?? 0), $lines,
            $number($data['discount_amount'] ?? null), $number($data['referral_discount'] ?? null), $number($data['base_grand_total'] ?? null), $now]));
    }

    /** A line's free quantity leaves stock on a line of its own, made again on every save. */
    protected function withGivenFree(array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => empty($row['is_given_free'])));
        $free = [];
        foreach ($rows as $row) {
            if (empty($row['is_free_item']) && filled($row['item_id'] ?? null) && Decimal::is($row['free_qty'] ?? null) && bccomp((string) $row['free_qty'], '0', 6) > 0) {
                $free[] = ['item_id' => $row['item_id'], 'qty' => $row['free_qty'], 'uom_id' => ($row['free_uom_id'] ?? null) ?: ($row['uom_id'] ?? null), 'rate' => '0',
                    'is_free_item' => true, 'is_given_free' => true, 'warehouse_id' => $row['warehouse_id'] ?? null, 'batch_id' => $row['batch_id'] ?? null, 'cost_center_id' => $row['cost_center_id'] ?? null];
            }
        }

        return [...$rows, ...$free];
    }

    /** A mistake on a line made from a free quantity is shown on the line the quantity was typed on. */
    public function validate(array $data, ?Document $existing): void
    {
        if (filled($data['delivery_van_id'] ?? null)
            && ! DB::table('warehouses')->where(['id' => $data['delivery_van_id'], 'company_id' => $data['company_id'] ?? null, 'is_van' => true, 'is_group' => false])->exists()) {
            throw ValidationException::withMessages(['delivery_van_id' => __('Who delivers must be one of this company\'s sales vans. Choose a van from the list, or leave it empty when the customer collects.')]);
        }
        try {
            parent::validate($data, $existing);
        } catch (ValidationException $e) {
            $rows = array_values($data['items'] ?? []);
            $typed = array_keys(array_filter($rows, fn ($row) => empty($row['is_free_item']) && Decimal::is($row['free_qty'] ?? null) && bccomp((string) $row['free_qty'], '0', 6) > 0));
            $made = array_keys(array_filter($rows, fn ($row) => ! empty($row['is_given_free'])));
            $from = count($typed) === count($made) ? array_combine($made, $typed) : [];
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                if (preg_match('/^items\.(\d+)\.(.+)$/', $key, $m) && isset($from[(int) $m[1]])) {
                    $line = $from[(int) $m[1]];
                    $messages = array_map(fn ($text) => str_replace(__('Row :n', ['n' => (int) $m[1] + 1]).':', __('Row :n', ['n' => $line + 1]).':', $text), $messages);
                    $key = "items.{$line}.".(in_array($m[2], ['qty', 'uom_id', 'serial_nos'], true) ? 'free_qty' : $m[2]);
                }
                $errors[$key] ??= $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    /** A referral code's discount comes off the whole invoice, after every other discount (spec §6.3). */
    protected function documentDiscount(array $data, string $gross): array
    {
        [$data, $discount] = parent::documentDiscount($data, $gross);
        $referral = app(Referrals::class)->find($data['referral_code'] ?? null, (int) ($data['company_id'] ?? 0));
        $data['referral_code'] = filled($data['referral_code'] ?? null) ? trim((string) $data['referral_code']) : null;
        $data['referral_code_id'] = $referral?->id;
        $data['referral_discount'] = app(Referrals::class)->discount($referral, bcsub($gross, $discount, 3), (string) ($data['conversion_rate'] ?? '1'));

        return [$data, bcadd($discount, $data['referral_discount'], 3)];
    }

    protected function postsReceivable(): bool
    {
        return true;
    }

    protected function hasCogsAccount(): bool
    {
        return true;
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        $this->warnBelowCost($data);
        $errors = [];
        if ((int) ($data['redeem_points'] ?? 0) > 0) {
            $company = Company::query()->find($data['company_id']);
            $errors += match (true) {
                ! app(Loyalty::class)->program((int) $data['customer_id']) => ['redeem_points' => __('This customer isn\'t in a loyalty program. Choose one on the customer first.')],
                (int) $data['redeem_points'] > (int) $data['loyalty_balance'] => ['redeem_points' => __('The customer has :points points to spend.', ['points' => (int) $data['loyalty_balance']])],
                (int) $data['currency_id'] !== (int) $company?->default_currency_id => ['redeem_points' => __('Points can be spent on invoices in the company\'s currency only.')],
                bccomp((string) $data['loyalty_amount'], bcsub((string) $data['grand_total'], (string) ($data['withholding_amount'] ?? '0'), 3), 3) > 0 => ['redeem_points' => __('The points are worth more than the invoice. Spend fewer points.')],
                default => [],
            };
        }
        if (filled($data['commission_rate'] ?? null) && (! Decimal::is($data['commission_rate']) || bccomp((string) $data['commission_rate'], '0', 9) < 0 || bccomp((string) $data['commission_rate'], '100', 9) > 0)) {
            $errors['commission_rate'] = __('The commission is a percentage from 0 to 100.');
        }
        if (filled($data['referral_code'] ?? null) && ($error = app(Referrals::class)->error((string) $data['referral_code'],
            app(Referrals::class)->find($data['referral_code'], (int) $data['company_id']), Carbon::parse($data['posting_date'])->toDateString(), $existing?->getKey()))) {
            $errors['referral_code'] = $error;
        }

        return $errors + parent::documentErrors($data, $existing) + $this->plannedErrors($data) + SellingChain::linkErrors($data, [
            'so_detail_id' => ['sales_order_items', 'sales_orders'], 'dn_detail_id' => ['delivery_note_items', 'delivery_notes'], 'quotation_detail_id' => ['quotation_items', 'quotations'],
        ]);
    }

    /** What is paid now and what stays to pay, in the invoice's currency. */
    public static function paidNow(array $data): array
    {
        $number = fn (string $name) => Decimal::is($data[$name] ?? null) ? (string) $data[$name] : '0';
        $owed = bcsub($number('grand_total'), $number('loyalty_amount'), 3);
        $paid = match (true) {
            blank($data['paid_now_method_id'] ?? null) => '0.000',
            filled($data['paid_now_amount'] ?? null) => bcadd($number('paid_now_amount'), '0', 3),
            (int) ($data['instalment_count'] ?? 0) > 0 => bcadd($number('down_payment'), '0', 3),
            default => $owed,
        };

        return [$paid, bcsub($owed, $paid, 3)];
    }

    /** Payments planned one by one cover exactly what is left to pay, none before the invoice. */
    private function plannedErrors(array $data): array
    {
        [, $left] = self::paidNow($data);
        $planned = $data['planned_payments'] ?? [];
        if (! $planned) {
            return ($data['pay_rest'] ?? null) === 'In parts' && (int) ($data['instalment_count'] ?? 0) < 1 && bccomp($left, '0', 3) > 0
                ? ['pay_rest' => __('Add the payments: when each part is due and how much.')] : [];
        }
        $errors = [];
        $date = Carbon::parse($data['posting_date'])->toDateString();
        $sum = '0';
        foreach ($planned as $i => $payment) {
            if (Carbon::parse($payment['due_date'])->toDateString() < $date) {
                $errors["planned_payments.{$i}.due_date"] = __('Payment :n can\'t be due before the invoice date.', ['n' => $i + 1]);
            }
            if (bccomp((string) $payment['payment_amount'], '0', 3) <= 0) {
                $errors["planned_payments.{$i}.payment_amount"] = __('Payment :n needs an amount more than 0.', ['n' => $i + 1]);
            }
            $sum = bcadd($sum, (string) $payment['payment_amount'], 3);
        }
        if (bccomp($sum, $left, 3) !== 0) {
            $digits = (int) (DB::table('currencies')->where('id', $data['currency_id'])->value('fraction_digits') ?? 0);
            $errors['planned_payments'] = __('The planned payments are :sum, but :left is left to pay. Change them so they add up to it.', [
                'sum' => Money::format($sum, max($digits, self::places($sum))), 'left' => Money::format($left, max($digits, self::places($left)))]);
        }

        return $errors;
    }

    /** Decimals an amount really uses, so 0.5 of a dinar isn't shown as 1. */
    private static function places(string $amount): int
    {
        return strlen(rtrim(explode('.', $amount)[1] ?? '', '0'));
    }

    /** Spec §6.3: a warning (not a stop) when a line sells below what the stock cost. */
    private function warnBelowCost(array $data): void
    {
        $below = [];
        // What is left of each price after the discount on the whole document (the territory's usual one, a typed one) and the referral discount.
        $off = bcadd((string) ($data['discount_amount'] ?? '0') ?: '0', (string) ($data['referral_discount'] ?? '0') ?: '0', 3);
        $afterReferral = bccomp((string) ($data['total'] ?? '0'), '0', 3) > 0
            ? bcdiv(bcsub((string) $data['total'], $off, 9), (string) $data['total'], 9) : '1';
        foreach ($data['items'] ?? [] as $i => $row) {
            if (! empty($row['is_free_item']) || blank($row['warehouse_id'] ?? null) || ! Decimal::is($row['rate'] ?? null) || ! Decimal::is($row['conversion_factor'] ?? null) || bccomp((string) $row['conversion_factor'], '0', 9) === 0) {
                continue;
            }
            $cost = DB::table('bins')->where(['item_id' => $row['item_id'], 'warehouse_id' => $row['warehouse_id']])->value('valuation_rate');
            $price = bcdiv(bcmul(bcmul((string) $row['rate'], $afterReferral, 9), (string) ($data['conversion_rate'] ?: '1'), 9), (string) $row['conversion_factor'], 9);
            if ($cost !== null && bccomp((string) $cost, '0', 9) > 0 && bccomp($price, (string) $cost, 3) < 0) {
                $below[] = __('Row :n: :item sells at :price, below its cost of :cost.', ['n' => $i + 1, 'item' => $row['item_name'] ?? '',
                    'price' => Money::format(bcadd($price, '0.0005', 3), 0), 'cost' => Money::format(bcadd((string) $cost, '0.0005', 3), 0)]);
            }
        }
        if ($below && (! app()->runningInConsole() || app()->runningUnitTests())) {
            Notice::warning(__('Selling below cost'))->body(implode(' ', $below))->persistent()->send();
        }
    }

    /** A line delivered with a Delivery Note doesn't move stock again (spec §6.3: posted exactly once). */
    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        if (empty($row['is_given_free']) && filled($row['free_qty'] ?? null)) {
            if (! Decimal::is($row['free_qty']) || bccomp((string) $row['free_qty'], '0', 6) < 0) {
                return ["items.{$i}.free_qty" => __('Row :n: the free quantity can\'t be less than 0.', ['n' => $n])];
            }
            if ($item->has_serial_no && bccomp((string) $row['free_qty'], '0', 6) > 0) {
                return ["items.{$i}.free_qty" => __('Row :n: :item is sold by serial number. To give one free, add it on a line of its own with a 100% discount, and its serial number.', ['n' => $n, 'item' => $item->item_name])];
            }
        }
        // An order line in a company that delivers with Delivery Notes: the delivery note moves the stock, before or after billing.
        $deliveredSeparately = filled($row['so_detail_id'] ?? null) && $company->uses_delivery_notes && empty($data['update_stock']);
        if (blank($row['dn_detail_id'] ?? null) && ! $deliveredSeparately) {
            return parent::rowErrors($i, $n, $item, $row, $data, $company);
        }
        if (! empty($data['update_stock'])) {
            return ["items.{$i}.item_id" => __('Row :n: these goods already left stock with their delivery note. Untick "Update Stock".', ['n' => $n])];
        }
        $account = Account::query()->find($row['income_account_id'] ?? null);

        return ! $account || $account->company_id !== $company->id || $account->is_group
            ? ["items.{$i}.income_account_id" => __('Row :n: choose the sales account, or set one on the company or the item.', ['n' => $n])] : [];
    }

    public function onSubmit(Document $document): void
    {
        parent::onSubmit($document);
        app(SellingChain::class)->apply($document, 1, self::TARGETS);
        // Goods this invoice took out of stock count as delivered on the order, so no delivery note takes them again.
        if ($document->update_stock) {
            app(SellingChain::class)->apply($document, 1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        }
        $this->quotations($document);
        app(Referrals::class)->onSubmit($document);
    }

    public function actions(): array
    {
        return [...parent::actions(), new DocumentAction('markReviewed', __('Mark reviewed'), 'heroicon-o-check-badge',
            fn (Document $d, User $u) => filled($d->pos_review) && ! $d->pos_reviewed_at && app(Approvals::class)->canApprove($u),
            function (Document $d, User $u) {
                DB::table('sales_invoices')->where('id', $d->getKey())->update(['pos_reviewed_by' => $u->name, 'pos_reviewed_at' => now()]);

                return $d->refresh();
            },
            __('Marked as reviewed.'))];
    }

    protected function afterPosting(Document $invoice): void
    {
        app(Loyalty::class)->onInvoiceSubmit($invoice);
    }

    public function beforeCancel(Document $document): void
    {
        parent::beforeCancel($document);
        app(Referrals::class)->beforeCancel($document);
    }

    public function onCancel(Document $document): void
    {
        parent::onCancel($document);
        app(Referrals::class)->onCancel($document);
        app(Loyalty::class)->onCancel('sales_invoice', (int) $document->getKey());
        app(SellingChain::class)->apply($document, -1, self::TARGETS);
        if ($document->update_stock) {
            app(SellingChain::class)->apply($document, -1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        }
        $this->quotations($document);
    }

    private const TARGETS = [
        'so_detail_id' => ['sales_order_items', 'billed_qty', 'sales_order'],
        'dn_detail_id' => ['delivery_note_items', 'billed_qty', 'delivery_note'],
    ];

    private function quotations(Document $invoice): void
    {
        $lines = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $invoice->getKey()])->whereNotNull('quotation_detail_id')->pluck('quotation_detail_id');
        DB::table('quotation_items')->whereIn('id', $lines)->distinct()->pluck('parent_id')->each(fn ($id) => app(SellingChain::class)->refresh('quotation', (int) $id));
    }

    protected function post(Document $invoice, Company $company): void
    {
        $rows = $this->documents->rows($invoice, 'items')->values();
        $date = $invoice->posting_date->toDateString();
        [$lines, $receivable] = $this->saleLines($invoice, $company, $rows, $this->documents->rows($invoice, 'taxes'));

        if ($invoice->update_stock) {
            $lines = [...$lines, ...$this->deliver($invoice, $company, $rows, $date)];
        }

        $this->ledger->post($invoice, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['base_grand_total' => $receivable]);
    }

    /**
     * The sale's own ledger lines: what the customer owes, the sales, the discount and the taxes.
     *
     * @param  iterable<object>  $rows
     * @param  iterable<object>  $taxes
     * @return array{0: list<array<string, mixed>>, 1: string} the lines, and what the customer owes in the company's currency
     */
    public function saleLines(Document $invoice, Company $company, iterable $rows, iterable $taxes): array
    {
        $lines = [];
        $receivable = '0';
        $discount = '0';

        foreach ($rows as $row) {
            $amount = $this->base((string) $row->net_amount, $invoice);
            $receivable = bcadd($receivable, $amount, 3);
            // With a discount account (the territory's), the sale is booked at its full amount and the discount apart, as in ERPNext.
            $gross = $invoice->discount_account_id ? $this->base($this->beforeDiscount($row), $invoice) : $amount;
            $discount = bcadd($discount, bcsub($gross, $amount, 3), 3);
            $lines[] = ['account_id' => (int) $row->income_account_id, 'debit' => '0', 'credit' => $gross, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->id ?? null, 'remarks' => $row->item_name];
        }
        if (bccomp($discount, '0', 3) !== 0) {
            $lines[] = ['account_id' => (int) $invoice->discount_account_id, 'debit' => $discount, 'credit' => '0', 'cost_center_id' => $invoice->cost_center_id, 'remarks' => __('Discount')];
        }
        foreach ($taxes as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $invoice);
            $receivable = bcadd($receivable, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $invoice->cost_center_id, 'remarks' => $tax->description];
        }
        array_unshift($lines, ['account_id' => (int) ($invoice->receivable_account_id ?: $company->default_receivable_account_id), 'debit' => $receivable, 'credit' => '0',
            'party_type' => 'customer', 'party_id' => (int) $invoice->customer_id, 'cost_center_id' => $invoice->cost_center_id]);

        return [$lines, $receivable];
    }

    /** Its own design in the React screens (Aga, 2027-01-02). */
    public function screen(): ?string
    {
        return 'sales_invoice';
    }

    public function screenProps(User $user, ?Document $document): array
    {
        return app(SalesInvoiceScreen::class)->props($user, $document);
    }

    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return app(SalesInvoiceScreen::class)->info($data, $user, $document);
    }

    public function personalForm(): array
    {
        return SalesInvoiceScreen::options();
    }

    public function alwaysShown(): array
    {
        return ['currency_id', 'conversion_rate', 'paid_now_method_id', 'paid_now_amount', 'due_date', 'pay_rest', 'planned_payments', 'approval_pin'];
    }

    /** Stock out (bundles: their components) and the cost of what was sold. */
    private function deliver(Document $invoice, Company $company, $rows, string $date): array
    {
        return app(StockOut::class)->post($invoice, $company, $rows, $date);
    }
}

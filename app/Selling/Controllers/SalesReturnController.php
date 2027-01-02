<?php

namespace App\Selling\Controllers;

use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\DamagedGoods;
use App\Inventory\StockAccounts;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Selling\Loyalty;
use App\Selling\SalesReturnScreen;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/** Sales Return (credit note): the sale reversed, goods back into stock at the cost they left at. */
class SalesReturnController extends ReturnController
{
    public const GOOD = 'Good';

    public const DAMAGED = 'Damaged';

    public const MIXED = 'Some damaged';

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

    protected function postsReceivable(): bool
    {
        return true;
    }

    public function prepare(array $data): array
    {
        $approving = filled($data['approval_pin'] ?? null);
        $noReceipt = $this->withoutReceipt($data);
        if ($noReceipt && blank($data['customer_id'] ?? null) && ($data['refund_mode'] ?? null) === 'Refund' && filled($data['company_id'] ?? null)) {
            $data['customer_id'] = self::walkIn((int) $data['company_id']);
        }
        foreach ($noReceipt ? $data['items'] ?? [] : [] as $i => $row) {
            $data['items'][$i]['is_kept'] = false; // only an invoice says what was free
        }

        $data = parent::prepare($data);

        $condition = empty($data['update_stock']) ? self::GOOD : (($data['goods_condition'] ?? null) ?: self::GOOD);
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['damaged_qty'] = ! empty($row['is_kept']) ? null : match ($condition) {
                self::DAMAGED => $row['qty'] ?? null, self::MIXED => $row['damaged_qty'] ?? null, default => null,
            };
        }
        $data['total_qty'] = array_reduce($data['items'] ?? [], fn (string $s, array $r) => bcadd($s, empty($r['is_kept']) && Decimal::is($r['qty'] ?? null) ? (string) $r['qty'] : '0', 6), '0');

        // An approval is for the return the manager saw: change its goods or its money and it is asked again.
        $seen = self::approvalKey($data);
        if ($approving) {
            $data['approved_for'] = $seen;
        } elseif (filled($data['approved_by_id'] ?? null) && filled($data['approved_for'] ?? null) && $data['approved_for'] !== $seen) {
            $data['approved_by_id'] = $data['approved_by'] = $data['approved_for'] = null;
        }

        return $data;
    }

    /** What a manager's approval was given for: whose goods, what at which price, and the money given back. */
    public static function approvalKey(array $data): string
    {
        $number = fn (mixed $v) => Decimal::is($v) ? bcadd((string) $v, '0', 9) : '0.000000000';
        $refund = ($data['refund_mode'] ?? null) === 'Refund';

        return hash('sha256', (string) json_encode([(int) ($data['customer_id'] ?? 0), (int) ($data['return_against_id'] ?? 0), (int) ($data['currency_id'] ?? 0),
            collect($data['items'] ?? [])->map(fn ($row) => [(int) ($row['invoice_detail_id'] ?? 0), (int) ($row['item_id'] ?? 0), (int) ($row['uom_id'] ?? 0),
                $number($row['qty'] ?? null), $number($row['rate'] ?? null), ! empty($row['is_kept'])])->values()->all(),
            $refund, $refund && ! empty($data['cash_first']), $refund ? (int) ($data['payment_method_id'] ?? 0) : 0, $number($data['base_grand_total'] ?? null)]));
    }

    /** Who a refund without a receipt is for when nobody is named: the customer the company's till sells to, else its only walk-in customer. */
    public static function walkIn(int $companyId): ?int
    {
        $id = DB::table('pos_profiles as p')->join('customers as c', 'c.id', '=', 'p.customer_id')->where(['p.company_id' => $companyId, 'c.is_enabled' => true])->orderBy('p.id')->value('c.id');
        $walkIns = $id ? collect() : DB::table('customers')->where(['is_walk_in' => true, 'is_enabled' => true])->limit(2)->pluck('id');

        return $id ? (int) $id : ($walkIns->count() === 1 ? (int) $walkIns->first() : null);
    }

    /**
     * Free goods they keep and pay for, at what they paid for the same item (or its list price), taken off the return.
     * The row stands against the free line, so those goods can't come back as free ones later.
     */
    protected function keptRow(array $row, object $line, string $kept): array
    {
        $price = self::keptPrice($line);
        $qty = Decimal::is($row['qty'] ?? null) ? (string) $row['qty'] : '0';
        $minus = fn (string $amount) => bccomp($amount, '0', 3) > 0 ? '-'.$amount : $amount;

        return array_merge($row, [
            'item_id' => $line->item_id, 'uom_id' => $line->uom_id, '_sold_factor' => $line->conversion_factor === null ? null : (string) $line->conversion_factor, 'discount_percentage' => null,
            'rate' => $price === null ? null : TaxCalculator::round(bcmul($price, $kept, 12)),
            '_row_amount' => $minus(TaxCalculator::round(bcmul(bcmul($price ?? '0', $kept, 12), $qty, 12))), '_invoice_amount' => $minus(TaxCalculator::round(bcmul($price ?? '0', $qty, 12))),
            'account_id' => $line->income_account_id, 'expense_account_id' => $line->expense_account_id, 'cost_center_id' => $line->cost_center_id, 'warehouse_id' => $line->warehouse_id,
            'is_kept' => true, 'is_free_item' => false, 'serial_nos' => null,
        ]);
    }

    /** What one of a free line's units costs: as the customer paid for the same item on the invoice, else the list price. */
    public static function keptPrice(object $line): ?string
    {
        $paid = DB::table('sales_invoice_items')->where(['parent_type' => 'sales_invoice', 'parent_id' => $line->parent_id, 'item_id' => $line->item_id, 'is_free_item' => false])
            ->where('stock_qty', '>', 0)->orderBy('idx')->first(['amount', 'stock_qty']);
        if ($paid) {
            return bcdiv(bcmul((string) $paid->amount, (string) ($line->conversion_factor ?? '1'), 12), (string) $paid->stock_qty, 12);
        }

        return $line->price_list_rate === null ? null : (string) $line->price_list_rate;
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        $errors = parent::documentErrors($data, $existing);
        foreach ($data['items'] ?? [] as $i => $row) {
            if (empty($row['is_kept'])) {
                continue;
            }
            $line = DB::table('sales_invoice_items')->find($row['invoice_detail_id'] ?? null);
            if (! $line?->is_free_item) {
                $errors["items.{$i}.item_id"] ??= __('Row :n: only goods the invoice gave free can be kept and paid for.', ['n' => $i + 1]);
            } elseif (blank($row['rate'] ?? null)) {
                $errors["items.{$i}.qty"] ??= __('Row :n: :item has no price to charge. Let them keep it free, or give it a price in the price list.', ['n' => $i + 1, 'item' => $row['item_name'] ?? '']);
            }
        }
        if (! $errors && bccomp((string) ($data['grand_total'] ?? '0') ?: '0', '0', 3) < 0) {
            $errors['items'] = __('The free goods they keep cost more than the goods that came back. Lower how many they pay for, or sell those on a new invoice.');
        }

        return $errors;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        if (! empty($row['is_kept'])) {
            return []; // it never came back
        }
        $errors = [];
        $damaged = $row['damaged_qty'] ?? null;
        if (filled($damaged) && Decimal::is($row['qty'] ?? null)) {
            $uom = DB::table('uoms')->find($row['uom_id'] ?? null);
            $errors = array_filter(["items.{$i}.damaged_qty" => match (true) {
                ! Decimal::is($damaged) || bccomp((string) $damaged, '0', 6) < 0 => __('Row :n: type how many are damaged as a number, e.g. 3.', ['n' => $n]),
                bccomp((string) $damaged, (string) $row['qty'], 6) > 0 => __('Row :n: only :count came back, so no more than that can be damaged.', ['n' => $n, 'count' => rtrim(rtrim(bcadd((string) $row['qty'], '0', 6), '0'), '.')]),
                $uom?->must_be_whole_number && bccomp((string) $damaged, bcadd((string) $damaged, '0', 0), 6) !== 0 => __('Row :n: :uom is counted in whole numbers, so the quantity can\'t have decimals.', ['n' => $n, 'uom' => $uom->uom_name]),
                $item->has_serial_no && bccomp((string) $damaged, '0', 6) > 0 && ! $this->allDamaged($row) => __('Row :n: :item has serial numbers, so its good and damaged ones can\'t be on one return. Make one return for each.', ['n' => $n, 'item' => $item->item_name]),
                default => null,
            }]);
        }

        return $errors + parent::rowErrors($i, $n, $item, $row, $data, $company);
    }

    /**
     * The ledger lines of the return's own money: the sale taken back, its discount and taxes, and the refund.
     *
     * @param  iterable<object>  $rows
     * @param  iterable<object>  $taxes
     * @return array{0: list<array<string, mixed>>, 1: string} the lines, and what comes off the customer's account in the company's currency
     */
    public function returnLines(Document $return, Company $company, iterable $rows, iterable $taxes): array
    {
        $party = ['party_type' => 'customer', 'party_id' => (int) $return->customer_id];
        // Free goods kept and paid for take away from what comes back: the other side.
        $back = fn (string $amount) => bccomp($amount, '0', 3) < 0 ? ['debit' => '0', 'credit' => ltrim($amount, '-')] : ['debit' => $amount, 'credit' => '0'];
        $lines = [];
        $total = '0';

        $discount = '0';
        foreach ($rows as $row) {
            $amount = $this->base((string) $row->net_amount, $return);
            $total = bcadd($total, $amount, 3);
            // The invoice booked its discount apart: the sale comes back at its full amount, the discount back out of the discount account.
            $gross = $return->discount_account_id ? $this->base($this->beforeDiscount($row), $return) : $amount;
            $discount = bcadd($discount, bcsub($gross, $amount, 3), 3);
            $lines[] = ['account_id' => (int) $row->account_id, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->id ?? null,
                'remarks' => empty($row->is_kept) ? $row->item_name : __(':item, free ones they keep', ['item' => $row->item_name])] + $back($gross);
        }
        if (bccomp($discount, '0', 3) !== 0) {
            $lines[] = ['account_id' => (int) $return->discount_account_id, 'debit' => bccomp($discount, '0', 3) < 0 ? ltrim($discount, '-') : '0', 'credit' => bccomp($discount, '0', 3) < 0 ? '0' : $discount, 'cost_center_id' => $return->cost_center_id, 'remarks' => __('Discount')];
        }
        $receivable = (string) ($return->receivable_account_id ?: $company->default_receivable_account_id);
        foreach ($taxes as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $return);
            $total = bcadd($total, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $return->cost_center_id, 'remarks' => $tax->description];
        }
        $lines[] = ['account_id' => (int) $receivable, 'debit' => '0', 'credit' => $total, 'cost_center_id' => $return->cost_center_id] + $party;

        return [[...$lines, ...$this->refundLines($return, $company, $total, $party, $receivable)], $total];
    }

    protected function post(Document $return, Company $company, ?object $invoice): void
    {
        $date = $return->posting_date->toDateString();
        $rows = $this->documents->rows($return, 'items')->values();
        [$lines, $total] = $this->returnLines($return, $company, $rows, $this->documents->rows($return, 'taxes'));
        if ($return->update_stock) {
            $lines = [...$lines, ...$this->backIntoStock($return, $company, $rows->reject(fn ($row) => (bool) $row->is_kept)->values(), $date)];
        }

        $this->ledger->post($return, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('sales_returns')->where('id', $return->getKey())->update(['base_grand_total' => $total]);
    }

    /** Each returned line comes back at the cost it left stock at (from the invoice or its delivery note); without a receipt, at today's cost. */
    private function backIntoStock(Document $return, Company $company, $rows, string $date): array
    {
        $moves = [];
        $damagedTo = $rows->contains(fn ($row) => bccomp((string) ($row->damaged_qty ?? '0'), '0', 6) > 0) ? DamagedGoods::warehouse($company) : null;
        // The damaged part of a row goes to the damaged goods, the rest to the row's warehouse.
        $add = function (object $row, array $move) use (&$moves, $damagedTo) {
            $bad = bccomp((string) ($row->damaged_qty ?? '0'), '0', 6) > 0 && bccomp((string) $row->qty, '0', 6) > 0
                ? bcadd(bcdiv(bcmul($move['qty'], (string) $row->damaged_qty, 12), (string) $row->qty, 12), '0.0000005', 6) : '0';
            $bad = bccomp($bad, $move['qty'], 6) > 0 ? $move['qty'] : $bad;
            foreach ([[$move['warehouse_id'], bcsub($move['qty'], $bad, 6)], [$damagedTo, $bad]] as [$warehouse, $qty]) {
                if (bccomp($qty, '0', 6) > 0) {
                    $moves[] = ['warehouse_id' => (int) $warehouse, 'qty' => $qty] + $move;
                }
            }
        };
        foreach ($rows as $row) {
            $line = $row->invoice_detail_id ? DB::table('sales_invoice_items')->find($row->invoice_detail_id) : null;
            if (! $line) {
                // Without a receipt: back at what the item costs in that warehouse now (a bundle: each of its items).
                $item = DB::table('items')->find($row->item_id);
                $parts = Bundles::parts((int) $row->item_id) ?? ($item?->is_stock_item ? [(int) $row->item_id => '1'] : []);
                foreach (bccomp((string) $row->stock_qty, '0', 6) > 0 ? $parts : [] as $id => $each) {
                    $rate = DB::table('bins')->where(['item_id' => $id, 'warehouse_id' => $row->warehouse_id])->value('valuation_rate')
                        ?? DB::table('bins')->where('item_id', $id)->where('valuation_rate', '>', 0)->orderByDesc('updated_at')->value('valuation_rate') ?? '0';
                    $add($row, ['item_id' => (int) $id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => bcmul((string) $row->stock_qty, $each, 6), 'batch_id' => null,
                        'incoming_rate' => (string) $rate, 'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) ($row->expense_account_id ?: $company->default_cogs_account_id), 'cost_center_id' => $row->cost_center_id]);
                }

                continue;
            }
            $out = DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_detail_id' => $line->id, 'is_cancelled' => false])->where('actual_qty', '<', 0)->get();
            $whole = (string) $line->stock_qty;
            if ($out->isEmpty() && $line->dn_detail_id) {
                $out = DB::table('stock_ledger_entries')->where(['voucher_type' => 'delivery_note', 'voucher_detail_id' => $line->dn_detail_id, 'is_cancelled' => false])->where('actual_qty', '<', 0)->get();
                // What left went out on the delivery note line, which may have been billed in parts: its share is of the note's quantity.
                $whole = (string) (DB::table('delivery_note_items')->where('id', $line->dn_detail_id)->value('stock_qty') ?? $whole);
            }
            foreach ($out as $sle) {
                // Its share of what left: multiplied before divided and rounded, so returning 1 of 3 brings back exactly 1.
                $qty = bccomp($whole, '0', 6) ? bcadd(bcdiv(bcmul(ltrim((string) $sle->actual_qty, '-'), (string) $row->stock_qty, 12), $whole, 12), '0.0000005', 6) : '0';
                if (bccomp($qty, '0', 6) <= 0) {
                    continue;
                }
                $add($row, ['item_id' => (int) $sle->item_id, 'warehouse_id' => (int) ($row->warehouse_id ?: $sle->warehouse_id), 'qty' => $qty, 'batch_id' => $sle->batch_id,
                    'incoming_rate' => bcdiv(ltrim((string) $sle->stock_value_difference, '-'), ltrim((string) $sle->actual_qty, '-'), 9),
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) ($row->expense_account_id ?: $company->default_cogs_account_id), 'cost_center_id' => $row->cost_center_id]);
            }
        }
        if (! $moves) {
            return [];
        }

        $values = $this->stock->post($return, $company->id, $date, $moves);
        $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => 'sales_return', 'voucher_id' => $return->getKey()])->get();
        foreach ($rows as $row) {
            if ($serials = BatchSerial::parse($row->serial_nos)) {
                foreach ($sles->where('voucher_detail_id', $row->getKey()) as $sle) {
                    app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                }
            }
        }

        $lines = [];
        foreach ($moves as $i => $move) {
            $lines[] = ['account_id' => (int) StockAccounts::of($company, $move['warehouse_id']), 'debit' => $values[$i], 'credit' => '0', 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
            $lines[] = ['account_id' => (int) $move['expense_account_id'], 'debit' => '0', 'credit' => $values[$i], 'cost_center_id' => $move['cost_center_id'], 'voucher_detail_id' => $move['voucher_detail_id']];
        }

        return $lines;
    }

    public function onSubmit(Document $document): void
    {
        parent::onSubmit($document);
        app(Loyalty::class)->onReturnSubmit($document);
    }

    public function onCancel(Document $document): void
    {
        parent::onCancel($document);
        app(Loyalty::class)->onCancel('sales_return', (int) $document->getKey());
    }

    /** Its own design in the React screens (Aga, 2027-01-02). */
    public function screen(): ?string
    {
        return 'sales_return';
    }

    public function screenProps(User $user, ?Document $document): array
    {
        return app(SalesReturnScreen::class)->props($user, $document);
    }

    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return app(SalesReturnScreen::class)->info($data, $user, $document);
    }

    public function alwaysShown(): array
    {
        return ['return_against_id', 'without_receipt', 'refund_mode', 'cash_first', 'payment_method_id', 'update_stock', 'goods_condition', 'set_warehouse_id', 'approval_pin',
            'items.warehouse_id', 'items.serial_nos', 'items.batch_id', 'items.uom_id', 'items.rate', 'items.damaged_qty', 'items.is_kept'];
    }

    protected function needsManagerPin(Document $document): bool
    {
        return (bool) $document->without_receipt;
    }
}

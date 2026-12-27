<?php

namespace App\Selling\Controllers;

use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\StockAccounts;
use App\Models\Company;
use App\Models\Document;
use App\Selling\Loyalty;
use Illuminate\Support\Facades\DB;

/** Sales Return (credit note): the sale reversed, goods back into stock at the cost they left at. */
class SalesReturnController extends ReturnController
{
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

    protected function post(Document $return, Company $company, ?object $invoice): void
    {
        $date = $return->posting_date->toDateString();
        $rows = $this->documents->rows($return, 'items')->values();
        $party = ['party_type' => 'customer', 'party_id' => (int) $return->customer_id];
        $lines = [];
        $total = '0';

        $discount = '0';
        foreach ($rows as $row) {
            $amount = $this->base((string) $row->net_amount, $return);
            $total = bcadd($total, $amount, 3);
            // The invoice booked its discount apart: the sale comes back at its full amount, the discount back out of the discount account.
            $gross = $return->discount_account_id ? $this->base($this->beforeDiscount($row), $return) : $amount;
            $discount = bcadd($discount, bcsub($gross, $amount, 3), 3);
            $lines[] = ['account_id' => (int) $row->account_id, 'debit' => $gross, 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
        }
        if (bccomp($discount, '0', 3) !== 0) {
            $lines[] = ['account_id' => (int) $return->discount_account_id, 'debit' => '0', 'credit' => $discount, 'cost_center_id' => $return->cost_center_id, 'remarks' => __('Discount')];
        }
        $receivable = (string) ($return->receivable_account_id ?: $company->default_receivable_account_id);
        foreach ($this->documents->rows($return, 'taxes') as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $return);
            $total = bcadd($total, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $return->cost_center_id, 'remarks' => $tax->description];
        }
        $lines[] = ['account_id' => (int) $receivable, 'debit' => '0', 'credit' => $total, 'cost_center_id' => $return->cost_center_id] + $party;

        if ($return->update_stock) {
            $lines = [...$lines, ...$this->backIntoStock($return, $company, $rows, $date)];
        }
        $lines = [...$lines, ...$this->refundLines($return, $company, $total, $party, $receivable)];

        $this->ledger->post($return, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('sales_returns')->where('id', $return->getKey())->update(['base_grand_total' => $total]);
    }

    /** Each returned line comes back at the cost it left stock at (from the invoice or its delivery note); without a receipt, at today's cost. */
    private function backIntoStock(Document $return, Company $company, $rows, string $date): array
    {
        $moves = [];
        foreach ($rows as $row) {
            $line = $row->invoice_detail_id ? DB::table('sales_invoice_items')->find($row->invoice_detail_id) : null;
            if (! $line) {
                // Without a receipt: back at what the item costs in that warehouse now (a bundle: each of its items).
                $item = DB::table('items')->find($row->item_id);
                $parts = Bundles::parts((int) $row->item_id) ?? ($item?->is_stock_item ? [(int) $row->item_id => '1'] : []);
                foreach (bccomp((string) $row->stock_qty, '0', 6) > 0 ? $parts : [] as $id => $each) {
                    $rate = DB::table('bins')->where(['item_id' => $id, 'warehouse_id' => $row->warehouse_id])->value('valuation_rate')
                        ?? DB::table('bins')->where('item_id', $id)->where('valuation_rate', '>', 0)->orderByDesc('updated_at')->value('valuation_rate') ?? '0';
                    $moves[] = ['item_id' => (int) $id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => bcmul((string) $row->stock_qty, $each, 6), 'batch_id' => null,
                        'incoming_rate' => (string) $rate, 'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) ($row->expense_account_id ?: $company->default_cogs_account_id), 'cost_center_id' => $row->cost_center_id];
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
                $moves[] = ['item_id' => (int) $sle->item_id, 'warehouse_id' => (int) ($row->warehouse_id ?: $sle->warehouse_id), 'qty' => $qty, 'batch_id' => $sle->batch_id,
                    'incoming_rate' => bcdiv(ltrim((string) $sle->stock_value_difference, '-'), ltrim((string) $sle->actual_qty, '-'), 9),
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) ($row->expense_account_id ?: $company->default_cogs_account_id), 'cost_center_id' => $row->cost_center_id];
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

    protected function needsManagerPin(Document $document): bool
    {
        return (bool) $document->without_receipt;
    }
}

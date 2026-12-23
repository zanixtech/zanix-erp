<?php

namespace App\Selling\Controllers;

use App\Inventory\BatchSerial;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Purchase Return (debit note): goods back to the supplier, what is owed to them lowered or refunded. */
class PurchaseReturnController extends ReturnController
{
    protected function kind(): string
    {
        return 'purchase';
    }

    protected function partyField(): string
    {
        return 'supplier_id';
    }

    protected function partyType(): string
    {
        return 'supplier';
    }

    public function beforeSubmit(Document $document): void
    {
        parent::beforeSubmit($document);
        // Goods sent back leave at their current cost; the difference from the price paid is posted to stock adjustment.
        if ($document->update_stock && ! Company::query()->whereKey($document->company_id)->value('stock_adjustment_account_id')) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock adjustment account (Setup → Company → Stock) before returning stock, so cost differences can be posted.')]);
        }
    }

    protected function post(Document $return, Company $company, ?object $invoice): void
    {
        $date = $return->posting_date->toDateString();
        $rows = $this->documents->rows($return, 'items')->values();
        $party = ['party_type' => 'supplier', 'party_id' => (int) $return->supplier_id];
        $lines = [];
        $total = '0';

        // Goods leaving stock go at their current cost; the difference from what was paid goes to stock adjustment.
        $moves = [];
        foreach ($rows as $r => $row) {
            $item = DB::table('items')->find($row->item_id);
            if ($return->update_stock && $item->is_stock_item) {
                $moves[$r] = ['item_id' => (int) $item->id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => bcmul((string) $row->stock_qty, '-1', 6), 'batch_id' => $row->batch_id,
                    'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $company->stock_adjustment_account_id, 'cost_center_id' => $row->cost_center_id];
            }
        }
        $values = $moves ? array_combine(array_keys($moves), $this->stock->post($return, $company->id, $date, array_values($moves))) : [];
        if ($moves) {
            $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => 'purchase_return', 'voucher_id' => $return->getKey()])->get();
            foreach ($rows as $row) {
                if ($serials = BatchSerial::parse($row->serial_nos)) {
                    foreach ($sles->where('voucher_detail_id', $row->getKey()) as $sle) {
                        app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                    }
                }
            }
        }

        foreach ($rows as $r => $row) {
            $amount = $this->base((string) $row->net_amount, $return);
            $total = bcadd($total, $amount, 3);
            if (isset($values[$r])) {
                $value = ltrim($values[$r], '-');
                $lines[] = ['account_id' => (int) $company->default_inventory_account_id, 'debit' => '0', 'credit' => $value, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
                if (bccomp($rest = bcsub($amount, $value, 3), '0', 3) !== 0) {
                    $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'credit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey()];
                }
            } else {
                // Without Update Stock it is a price-only debit note: a stock item's goods stay, so their account (stock, or received
                // not billed, already cleared) isn't touched; the difference goes to stock adjustment.
                $stockItem = (bool) DB::table('items')->where('id', $row->item_id)->value('is_stock_item');
                $lines[] = ['account_id' => (int) ($stockItem && $company->stock_adjustment_account_id ? $company->stock_adjustment_account_id : $row->account_id), 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
            }
        }
        foreach ($this->documents->rows($return, 'taxes') as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $return);
            $total = bcadd($total, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $return->cost_center_id, 'remarks' => $tax->description];
        }
        // The tax withheld on the invoice for these goods is no longer owed to the tax office; only the rest comes off the supplier.
        $withheld = $this->base((string) ($return->withheld_share ?? '0'), $return);
        if (bccomp($withheld, '0', 3) > 0) {
            $account = DB::table('suppliers')->join('tax_withholding_categories', 'tax_withholding_categories.id', '=', 'suppliers.tax_withholding_category_id')
                ->where('suppliers.id', $return->supplier_id)->value('tax_withholding_categories.account_id');
            $lines[] = ['account_id' => (int) $account, 'debit' => $withheld, 'credit' => '0', 'cost_center_id' => $return->cost_center_id, 'remarks' => __('Tax withheld')];
        }
        $owed = bcsub($total, $withheld, 3);
        // Off the payable account its invoice was posted to (the invoice's territory's, or the company's).
        $payable = (string) ($return->payable_account_id ?: $company->default_payable_account_id);
        $lines[] = ['account_id' => (int) $payable, 'debit' => $owed, 'credit' => '0', 'cost_center_id' => $return->cost_center_id] + $party;
        $lines = [...$lines, ...$this->refundLines($return, $company, $owed, $party, $payable)];

        $this->ledger->post($return, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('purchase_returns')->where('id', $return->getKey())->update(['base_grand_total' => $total]);
    }
}

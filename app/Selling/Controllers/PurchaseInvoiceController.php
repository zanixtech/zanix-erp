<?php

namespace App\Selling\Controllers;

use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;

/**
 * Purchase Invoice (spec §6.3): what the company owes the supplier, less any
 * withholding tax (spec §6.1). With "Update Stock" it also adds the goods to
 * stock at their net cost; otherwise a Purchase Receipt does that.
 */
class PurchaseInvoiceController extends InvoiceController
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

    protected function accountField(): string
    {
        return 'expense_account_id';
    }

    protected function post(Document $invoice, Company $company): void
    {
        $rows = $this->documents->rows($invoice, 'items')->values();
        $date = $invoice->posting_date->toDateString();
        $lines = [];
        $total = '0';

        // Goods into stock at their net cost (in the company's currency).
        $moves = [];
        $values = [];
        if ($invoice->update_stock) {
            foreach ($rows as $r => $row) {
                $item = DB::table('items')->find($row->item_id);
                if ($item->is_stock_item && bccomp((string) $row->stock_qty, '0', 6) > 0) {
                    $moves[$r] = ['item_id' => (int) $item->id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => (string) $row->stock_qty, 'batch_id' => $row->batch_id,
                        'incoming_rate' => bcdiv($this->base((string) $row->net_amount, $invoice), (string) $row->stock_qty, 9),
                        'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $company->stock_adjustment_account_id, 'cost_center_id' => $row->cost_center_id];
                }
            }
            if ($moves) {
                $posted = $this->stock->post($invoice, $company->id, $date, array_values($moves));
                $values = array_combine(array_keys($moves), $posted);
                $this->recordBatchesAndSerials($invoice);
            }
        }

        foreach ($rows as $r => $row) {
            $amount = $this->base((string) $row->net_amount, $invoice);
            $total = bcadd($total, $amount, 3);
            if (isset($values[$r])) {
                // The stock account takes exactly what the stock is worth; a rounding remainder goes to stock adjustment.
                $lines[] = ['account_id' => (int) $company->default_inventory_account_id, 'debit' => $values[$r], 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
                if (bccomp($rest = bcsub($amount, $values[$r], 3), '0', 3) !== 0) {
                    $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'credit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey()];
                }
            } else {
                $lines[] = ['account_id' => (int) $row->expense_account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $row->item_name];
            }
        }
        foreach ($this->documents->rows($invoice, 'taxes') as $tax) {
            $amount = $this->base((string) $tax->tax_amount, $invoice);
            $total = bcadd($total, $amount, 3);
            $lines[] = ['account_id' => (int) $tax->account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $invoice->cost_center_id, 'remarks' => $tax->description];
        }

        $withheld = $this->base((string) $invoice->withholding_amount, $invoice);
        if (bccomp($withheld, '0', 3) > 0) {
            $account = DB::table('suppliers')->join('tax_withholding_categories', 'tax_withholding_categories.id', '=', 'suppliers.tax_withholding_category_id')
                ->where('suppliers.id', $invoice->supplier_id)->value('tax_withholding_categories.account_id');
            $lines[] = ['account_id' => (int) $account, 'debit' => '0', 'credit' => $withheld, 'cost_center_id' => $invoice->cost_center_id, 'remarks' => __('Tax withheld')];
        }
        $lines[] = ['account_id' => (int) $company->default_payable_account_id, 'debit' => '0', 'credit' => bcsub($total, $withheld, 3),
            'party_type' => 'supplier', 'party_id' => (int) $invoice->supplier_id, 'cost_center_id' => $invoice->cost_center_id];

        $this->ledger->post($invoice, $company->id, $date, array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
        DB::table('purchase_invoices')->where('id', $invoice->getKey())->update(['base_grand_total' => $total]);
    }
}

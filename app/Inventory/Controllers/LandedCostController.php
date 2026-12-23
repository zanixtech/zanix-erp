<?php

namespace App\Inventory\Controllers;

use App\Accounting\GeneralLedger;
use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\StockAccounts;
use App\Inventory\StockLedger;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Landed Cost Voucher (spec §6.2): charges such as shipping and customs are
 * shared over received lines (by cost or by quantity) and added to their
 * cost. The stock ledger re-costs everything after the receipts, so goods
 * already sold get their cost of sales corrected; the charges leave their
 * accounts and enter the stock account.
 */
class LandedCostController extends DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly StockLedger $stock,
        private readonly GeneralLedger $ledger,
    ) {}

    public function prepare(array $data): array
    {
        $companyId = (int) ($data['company_id'] ?? 0);
        $lines = [];
        foreach ($data['receipts'] ?? [] as $i => $receipt) {
            $doc = $this->receipt($receipt['receipt_type'] ?? '', $receipt['receipt_name'] ?? '', $companyId);
            $data['receipts'][$i]['receipt_id'] = $doc?->id;
            foreach ($doc ? $this->stockLines($receipt['receipt_type'], $doc) : [] as $line) {
                $lines[] = ['receipt_type' => $receipt['receipt_type'], 'receipt_name' => $doc->name] + $line;
            }
        }

        $total = collect($data['charges'] ?? [])->reduce(fn (string $s, $c) => bcadd($s, Decimal::is($c['amount'] ?? null) ? (string) $c['amount'] : '0', 3), '0');
        $basis = ($data['distribute_by'] ?? 'Amount') === 'Quantity' ? 'qty' : 'amount';
        $sum = collect($lines)->reduce(fn (string $s, $l) => bcadd($s, (string) $l[$basis], 6), '0');
        $left = $total;
        foreach ($lines as $i => $line) {
            $share = $i === array_key_last($lines) ? $left
                : (bccomp($sum, '0', 6) ? TaxCalculator::round(bcdiv(bcmul($total, (string) $line[$basis], 12), $sum, 12)) : '0.000');
            $left = bcsub($left, $share, 3);
            $lines[$i]['applicable_charges'] = $share;
        }

        $data['items'] = $lines;
        $data['total_charges'] = $total;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        $errors = [];
        $seen = [];
        foreach ($data['receipts'] ?? [] as $i => $receipt) {
            $n = $i + 1;
            if (! $receipt['receipt_id']) {
                $errors["receipts.{$i}.receipt_name"] = __('Row :n: :name isn\'t a submitted receipt of this company that added stock.', ['n' => $n, 'name' => $receipt['receipt_name'] ?? '']);
            } elseif (isset($seen[$receipt['receipt_type'].$receipt['receipt_id']])) {
                $errors["receipts.{$i}.receipt_name"] = __('Row :n: :name is already in row :first.', ['n' => $n, 'name' => $receipt['receipt_name'], 'first' => $seen[$receipt['receipt_type'].$receipt['receipt_id']]]);
            } else {
                $seen[$receipt['receipt_type'].$receipt['receipt_id']] = $n;
            }
        }
        foreach ($data['charges'] ?? [] as $i => $charge) {
            $account = Account::query()->find($charge['account_id'] ?? null);
            if (! $account || $account->company_id !== $companyId || $account->is_group) {
                $errors["charges.{$i}.account_id"] = __('Row :n: choose an account of this company that is not a group.', ['n' => $i + 1]);
            }
            if (! Decimal::is($charge['amount'] ?? null) || bccomp((string) $charge['amount'], '0', 3) <= 0) {
                $errors["charges.{$i}.amount"] = __('Row :n: the amount must be more than 0.', ['n' => $i + 1]);
            }
        }
        if (! $errors && empty($data['items'])) {
            $errors['receipts'] = __('These receipts have no stock lines to add costs to.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function onSubmit(Document $document): void
    {
        $this->apply($document, 1);
    }

    public function onCancel(Document $document): void
    {
        $this->apply($document, -1, cancelling: true);
    }

    /**
     * Submitted landed cost vouchers that added cost to these receipt lines. Their receipt can't be cancelled under them:
     * the added cost would stay in stock with nothing to carry it, and the voucher could no longer be cancelled.
     *
     * @param  list<int>  $lineIds
     */
    public static function on(string $receiptType, array $lineIds): Collection
    {
        return DB::table('landed_cost_items')->join('landed_cost_vouchers', 'landed_cost_vouchers.id', '=', 'landed_cost_items.parent_id')
            ->where(['landed_cost_items.receipt_type' => $receiptType, 'landed_cost_vouchers.docstatus' => 1])
            ->whereIn('landed_cost_items.receipt_line_id', $lineIds)->pluck('landed_cost_vouchers.name')->unique()->values();
    }

    /** Adds (or, cancelled, removes) each line's share to its receipt's cost, and posts the stock and charges. */
    private function apply(Document $voucher, int $sign, bool $cancelling = false): void
    {
        $company = Company::query()->findOrFail($voucher->company_id);
        $rates = [];
        foreach ($this->documents->rows($voucher, 'items') as $line) {
            $sle = DB::table('stock_ledger_entries')->where(['voucher_type' => $line->receipt_type, 'voucher_detail_id' => $line->receipt_line_id, 'is_cancelled' => false])
                ->where('actual_qty', '>', 0)->first();
            if (! $sle) {
                throw ValidationException::withMessages(['receipts' => __(':name is cancelled or no longer adds stock, so its cost can\'t change.', ['name' => $line->receipt_name])]);
            }
            $perUnit = bcdiv(bcmul((string) $line->applicable_charges, (string) $sign, 3), (string) $sle->actual_qty, 9);
            $rates[(int) $sle->id] = bcadd((string) ($rates[(int) $sle->id] ?? $sle->incoming_rate), $perUnit, 9);
        }

        $changes = $this->stock->revalue($voucher, $rates);

        if ($cancelling) {
            $this->ledger->reverse($voucher, auth()->user());

            return;
        }

        $added = array_reduce($changes, fn (string $s, string $c) => bcadd($s, $c, 3), '0');
        $byAccount = [];
        foreach (DB::table('stock_ledger_entries')->whereIn('id', array_keys($changes))->pluck('warehouse_id', 'id') as $id => $warehouseId) {
            $account = StockAccounts::of($company, (int) $warehouseId);
            $byAccount[$account] = bcadd($byAccount[$account] ?? '0', (string) $changes[$id], 3);
        }
        $lines = [];
        foreach ($byAccount as $account => $amount) {
            $lines[] = ['account_id' => (int) $account, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Landed costs')];
        }
        foreach ($this->documents->rows($voucher, 'charges') as $charge) {
            $lines[] = ['account_id' => (int) $charge->account_id, 'debit' => '0', 'credit' => (string) $charge->amount, 'cost_center_id' => $company->default_cost_center_id, 'remarks' => $charge->description];
        }
        if (bccomp($rest = bcsub((string) $voucher->total_charges, $added, 3), '0', 3) !== 0) {
            $lines[] = ['account_id' => (int) $company->stock_adjustment_account_id, 'debit' => bccomp($rest, '0', 3) > 0 ? $rest : '0', 'credit' => bccomp($rest, '0', 3) < 0 ? ltrim($rest, '-') : '0', 'cost_center_id' => $company->default_cost_center_id];
        }
        $this->ledger->post($voucher, $company->id, $voucher->posting_date->toDateString(), array_values(array_filter($lines, fn ($l) => bccomp($l['debit'], '0', 3) || bccomp($l['credit'], '0', 3))), auth()->user());
    }

    private function receipt(string $type, string $name, int $companyId): ?object
    {
        if (! in_array($type, ['purchase_receipt', 'purchase_invoice'], true)) {
            return null;
        }
        $doc = DB::table($type.'s')->where(['name' => trim($name), 'company_id' => $companyId, 'docstatus' => 1])->first();

        return $doc && ($type === 'purchase_receipt' || $doc->update_stock) ? $doc : null;
    }

    /** @return list<array{receipt_line_id: int, item_id: int, qty: string, amount: string}> stock lines with their cost in company currency */
    private function stockLines(string $type, object $doc): array
    {
        return DB::table($type.'_items')->join('items', 'items.id', '=', "{$type}_items.item_id")
            ->where(["{$type}_items.parent_type" => $type, "{$type}_items.parent_id" => $doc->id, 'items.is_stock_item' => true])->orderBy("{$type}_items.idx")
            ->get(["{$type}_items.*"])->map(fn ($r) => [
                'receipt_line_id' => (int) $r->id, 'item_id' => (int) $r->item_id, 'qty' => (string) $r->stock_qty,
                'amount' => $type === 'purchase_receipt' ? (string) $r->base_net_amount : TaxCalculator::round(bcmul((string) $r->net_amount, (string) $doc->conversion_rate, 9)),
            ])->all();
    }
}

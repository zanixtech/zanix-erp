<?php

namespace App\Inventory\Controllers;

use App\Accounting\GeneralLedger;
use App\Inventory\StockAccounts;
use App\Inventory\StockLedger;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock count (ERPNext's Stock Reconciliation, spec §6.2): the counted
 * quantity of each item replaces what the books say on that date, and the
 * difference in value is posted against the difference account. The same
 * document enters opening stock.
 */
class StockReconciliationController extends DocumentController
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly GeneralLedger $ledger,
        private readonly DocumentService $documents,
    ) {}

    public function prepare(array $data): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $date = filled($data['posting_date'] ?? null) ? Carbon::parse($data['posting_date'])->toDateString() : now()->toDateString();
        $data['difference_account_id'] = ($data['difference_account_id'] ?? null)
            ?: (($data['purpose'] ?? '') === 'Opening Stock' ? $company?->opening_stock_account_id : $company?->stock_adjustment_account_id);

        $total = '0';
        foreach ($data['items'] ?? [] as $i => $row) {
            $row['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: ($data['warehouse_id'] ?? null);
            if (filled($row['item_id'] ?? null) && filled($row['warehouse_id'] ?? null)) {
                [$qty, $rate, $value] = $this->inBooks((int) $row['item_id'], (int) $row['warehouse_id'], $date, $data['name'] ?? null);
                $row['current_qty'] = $qty;
                $row['current_valuation_rate'] = $rate;
                if (Decimal::is($row['qty'] ?? null)) {
                    $newRate = Decimal::is($row['valuation_rate'] ?? null) ? (string) $row['valuation_rate'] : $rate;
                    $row['amount_difference'] = bcsub(bcadd(bcmul((string) $row['qty'], $newRate, 9), '0.0005', 3), $value, 3);
                    $total = bcadd($total, $row['amount_difference'], 3);
                }
            }
            $data['items'][$i] = $row;
        }
        $data['difference_amount'] = $total;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $companyId = (int) $data['company_id'];
        $errors = [];
        $seen = [];

        foreach ($data['items'] ?? [] as $i => $row) {
            $n = $i + 1;
            $item = DB::table('items')->find($row['item_id']);
            $warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null);
            if (! $item || ! $item->is_stock_item) {
                $errors["items.{$i}.item_id"] = __('Row :n: choose an item that keeps stock.', ['n' => $n]);

                continue;
            }
            if ($item->has_batch_no || $item->has_serial_no) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item uses batch or serial numbers. Enter its difference with a Material Receipt or Material Issue, so each batch or serial is right.', ['n' => $n, 'item' => $item->item_name]);

                continue;
            }
            if (! $warehouse || (int) $warehouse->company_id !== $companyId || $warehouse->is_group) {
                $errors["items.{$i}.warehouse_id"] = __('Row :n: choose a warehouse of this company that is not a group (or one above the table).', ['n' => $n]);

                continue;
            }
            $key = $item->id.'-'.$warehouse->id;
            if (isset($seen[$key])) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item in :warehouse is already in row :first. Count it on one row.', ['n' => $n, 'item' => $item->item_name, 'warehouse' => $warehouse->warehouse_name, 'first' => $seen[$key]]);
            }
            $seen[$key] = $n;

            if (! Decimal::is($row['qty'] ?? null) || bccomp((string) $row['qty'], '0', 6) < 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the counted quantity must be 0 or more.', ['n' => $n]);
            }
            if (Decimal::is($row['valuation_rate'] ?? null) && bccomp((string) $row['valuation_rate'], '0', 9) < 0) {
                $errors["items.{$i}.valuation_rate"] = __('Row :n: the valuation rate can\'t be negative.', ['n' => $n]);
            }
        }

        $account = Account::query()->find($data['difference_account_id'] ?? null);
        if (! $account || $account->company_id !== $companyId || $account->is_group) {
            $errors['difference_account_id'] = __('Choose the difference account: an account of this company that is not a group.');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        if (! Company::query()->whereKey($document->company_id)->value('default_inventory_account_id')) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock account (Setup → Company → Stock) before moving stock, so its value can be posted.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $rows = $this->documents->rows($document, 'items')->values();
        $date = $document->posting_date->toDateString();

        $values = $this->stock->post($document, $company->id, $date, $rows->map(fn (Document $row) => [
            'item_id' => (int) $row->item_id, 'warehouse_id' => (int) $row->warehouse_id, 'qty' => '0',
            'reconcile_qty' => (string) $row->qty, 'reconcile_rate' => $row->valuation_rate !== null ? (string) $row->valuation_rate : null,
            'voucher_detail_id' => $row->getKey(), 'expense_account_id' => (int) $document->difference_account_id, 'cost_center_id' => $company->default_cost_center_id,
        ])->all());

        $lines = [];
        $total = '0';
        foreach ($rows as $r => $row) {
            $value = $values[$r];
            $total = bcadd($total, $value, 3);
            DB::table('stock_reconciliation_items')->where('id', $row->getKey())->update(['amount_difference' => $value]);
            if (bccomp($value, '0', 3) === 0) {
                continue;
            }
            $up = bccomp($value, '0', 3) > 0;
            $amount = ltrim($value, '-');
            $other = $this->differenceAccount($company, $document, $up);
            DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_reconciliation', 'voucher_id' => $document->getKey(), 'voucher_detail_id' => $row->getKey()])->update(['expense_account_id' => $other]);
            $lines[] = ['account_id' => (int) StockAccounts::of($company, (int) $row->warehouse_id), 'debit' => $up ? $amount : '0', 'credit' => $up ? '0' : $amount, 'cost_center_id' => $company->default_cost_center_id, 'voucher_detail_id' => $row->getKey()];
            $lines[] = ['account_id' => $other, 'debit' => $up ? '0' : $amount, 'credit' => $up ? $amount : '0', 'cost_center_id' => $company->default_cost_center_id, 'voucher_detail_id' => $row->getKey()];
        }
        DB::table('stock_reconciliations')->where('id', $document->getKey())->update(['difference_amount' => $total]);

        if ($lines) {
            $this->ledger->post($document, $company->id, $date, $lines, auth()->user());
        }
    }

    /**
     * A surplus in a stock count goes to the company's surplus account when it
     * has one and the count uses the default adjustment account (Iraqi chart:
     * shortages 1326812, surpluses 232682); otherwise to the difference account.
     */
    private function differenceAccount(Company $company, Document $count, bool $surplus): int
    {
        return $surplus && $count->purpose === 'Stock Count' && $company->stock_surplus_account_id
            && (int) $count->difference_account_id === (int) $company->stock_adjustment_account_id
            ? (int) $company->stock_surplus_account_id
            : (int) $count->difference_account_id;
    }

    public function onCancel(Document $document): void
    {
        $this->stock->cancel($document);
        $this->ledger->reverse($document, auth()->user());
    }

    public function actions(): array
    {
        return [new DocumentAction(
            name: 'fetchItems',
            label: __('Fetch items'),
            icon: 'heroicon-o-arrow-down-on-square-stack',
            visible: fn (Document $d, User $user) => $d->docstatus === DocStatus::Draft && $d->warehouse_id
                && app(Permissions::class)->can($user, DocType::named('stock_reconciliation'), PermissionType::Write),
            handler: fn (Document $d, User $user) => $this->fetchItems($d, $user),
            success: __('Items with stock in the warehouse were added with their quantity in the books. Type what you counted.'),
        )];
    }

    /** Adds every item with stock in the count's warehouse that isn't on it yet, counted = in books. */
    public function fetchItems(Document $count, User $user): Document
    {
        $date = $count->posting_date->toDateString();
        $rows = $this->documents->rows($count, 'items')->map(fn (Document $r) => $r->only(['id', 'item_id', 'warehouse_id', 'qty', 'valuation_rate']))->values()->all();
        $have = collect($rows)->map(fn ($r) => $r['item_id'].'-'.$r['warehouse_id'])->flip();

        $items = DB::table('stock_ledger_entries')->where(['warehouse_id' => $count->warehouse_id, 'is_cancelled' => false])->where('posting_date', '<=', $date)
            ->distinct()->pluck('item_id');
        foreach (DB::table('items')->whereIn('id', $items)->orderBy('name')->get() as $item) {
            [$qty] = $this->inBooks((int) $item->id, (int) $count->warehouse_id, $date, $count->name);
            if (bccomp($qty, '0', 6) !== 0 && ! $have->has($item->id.'-'.$count->warehouse_id)) {
                $rows[] = ['item_id' => $item->id, 'warehouse_id' => $count->warehouse_id, 'qty' => $qty];
            }
        }

        return $this->documents->update($count, ['items' => $rows], $user);
    }

    /** @return array{0: string, 1: string, 2: string} quantity, rate and value in the books at the end of $date, without this count */
    private function inBooks(int $itemId, int $warehouseId, string $date, ?string $self): array
    {
        $last = DB::table('stock_ledger_entries')->where(['item_id' => $itemId, 'warehouse_id' => $warehouseId, 'is_cancelled' => false])
            ->where('posting_date', '<=', $date)->when($self, fn ($q) => $q->where('voucher_no', '<>', $self))
            ->orderByDesc('posting_date')->orderByDesc('id')->first();

        return $last ? [bcadd((string) $last->qty_after_transaction, '0', 6), (string) $last->valuation_rate, (string) $last->stock_value] : ['0', '0', '0.000'];
    }
}

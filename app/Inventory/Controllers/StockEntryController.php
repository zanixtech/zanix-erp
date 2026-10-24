<?php

namespace App\Inventory\Controllers;

use App\Accounting\GeneralLedger;
use App\Inventory\InventoryDocTypes as T;
use App\Inventory\StockLedger;
use App\Inventory\Valuation;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock Entry (spec §6.2): receipts, issues and transfers between warehouses.
 * Submitting moves the stock and posts its value: a receipt debits the stock
 * account, an issue credits it, against the row's difference account (by
 * default the company's stock adjustment account). Transfers stay on the
 * stock account. Cancelling reverses both.
 */
class StockEntryController extends DocumentController
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly GeneralLedger $ledger,
        private readonly DocumentService $documents,
    ) {}

    public function prepare(array $data): array
    {
        $type = $data['stock_entry_type'] ?? T::RECEIPT;
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $items = DB::table('items')->whereIn('id', array_filter(array_column($data['items'] ?? [], 'item_id')))->get()->keyBy('id');
        $total = '0';

        foreach ($data['items'] ?? [] as $i => $row) {
            $item = $items->get($row['item_id'] ?? null);
            $row['s_warehouse_id'] = $type === T::RECEIPT ? null : ($row['s_warehouse_id'] ?? null ?: ($data['from_warehouse_id'] ?? null));
            $row['t_warehouse_id'] = $type === T::ISSUE ? null : ($row['t_warehouse_id'] ?? null ?: ($data['to_warehouse_id'] ?? null));
            $row['uom_id'] = ($row['uom_id'] ?? null) ?: $item?->stock_uom_id;
            $row['conversion_factor'] = $item ? $this->factor($item, (int) $row['uom_id']) : '1';
            $qty = is_numeric($row['qty'] ?? null) ? (string) $row['qty'] : '0';
            $row['transfer_qty'] = bcmul($qty, (string) ($row['conversion_factor'] ?? '1'), 6);
            if ($type !== T::TRANSFER) {
                $row['expense_account_id'] = ($row['expense_account_id'] ?? null) ?: $company?->stock_adjustment_account_id;
            } else {
                $row['expense_account_id'] = null;
            }
            $row['cost_center_id'] = ($row['cost_center_id'] ?? null) ?: $company?->default_cost_center_id;
            if ($type === T::RECEIPT && is_numeric($row['basic_rate'] ?? null)) {
                $row['amount'] = Valuation::round(bcmul($qty, (string) $row['basic_rate'], 9));
                $total = bcadd($total, $row['amount'], 3);
            }
            $data['items'][$i] = $row;
        }

        if ($type === T::RECEIPT) {
            $data['total_value'] = $total;
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $type = $data['stock_entry_type'];
        $companyId = (int) $data['company_id'];
        $items = DB::table('items')->whereIn('id', array_column($data['items'] ?? [], 'item_id'))->get()->keyBy('id');
        $warehouses = DB::table('warehouses')->whereIn('id', array_filter(array_merge(array_column($data['items'] ?? [], 's_warehouse_id'), array_column($data['items'] ?? [], 't_warehouse_id'))))->get()->keyBy('id');
        $errors = [];

        foreach ($data['items'] ?? [] as $i => $row) {
            $n = $i + 1;
            $item = $items->get($row['item_id']);
            if (! $item || ! $item->is_stock_item || ! $item->is_enabled) {
                $errors["items.{$i}.item_id"] = __('Row :n: choose an enabled item that keeps stock.', ['n' => $n]);

                continue;
            }

            foreach (['s_warehouse_id' => [$type !== T::RECEIPT, __('From Warehouse')], 't_warehouse_id' => [$type !== T::ISSUE, __('To Warehouse')]] as $field => [$needed, $label]) {
                $warehouse = $warehouses->get($row[$field] ?? null);
                if ($needed && ! $warehouse) {
                    $errors["items.{$i}.{$field}"] = __('Row :n: choose the :field (or a default above the table).', ['n' => $n, 'field' => $label]);
                } elseif ($warehouse && ((int) $warehouse->company_id !== $companyId || $warehouse->is_group || ! $warehouse->is_enabled)) {
                    $errors["items.{$i}.{$field}"] = __('Row :n: :warehouse must be an enabled warehouse of this company that is not a group.', ['n' => $n, 'warehouse' => $warehouse->warehouse_name]);
                }
            }
            if ($type === T::TRANSFER && filled($row['s_warehouse_id'] ?? null) && ($row['s_warehouse_id'] ?? null) == ($row['t_warehouse_id'] ?? null)) {
                $errors["items.{$i}.t_warehouse_id"] = __('Row :n: the two warehouses are the same. Choose where the stock goes.', ['n' => $n]);
            }

            $qty = (string) ($row['qty'] ?? '0');
            $uom = DB::table('uoms')->find($row['uom_id']);
            if (! is_numeric($row['qty'] ?? null) || bccomp($qty, '0', 6) <= 0) {
                $errors["items.{$i}.qty"] = __('Row :n: the quantity must be more than 0.', ['n' => $n]);
            } elseif ($uom && $uom->must_be_whole_number && bccomp($qty, bcadd($qty, '0', 0), 6) !== 0) {
                $errors["items.{$i}.qty"] = __('Row :n: :uom is counted in whole numbers, so the quantity can\'t have decimals.', ['n' => $n, 'uom' => $uom->uom_name]);
            }
            if ((int) $row['uom_id'] !== (int) $item->stock_uom_id && ! DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id']])->exists()) {
                $errors["items.{$i}.uom_id"] = __('Row :n: :item has no conversion for this unit. Add it under the item\'s Other Units, or use its stock unit.', ['n' => $n, 'item' => $item->item_name]);
            }

            if ($type === T::RECEIPT && (! is_numeric($row['basic_rate'] ?? null) || bccomp((string) $row['basic_rate'], '0', 9) <= 0)) {
                $errors["items.{$i}.basic_rate"] = __('Row :n: enter the cost per unit of what is received.', ['n' => $n]);
            }
            if ($type !== T::TRANSFER) {
                $account = Account::query()->find($row['expense_account_id'] ?? null);
                if (! $account || $account->company_id !== $companyId || $account->is_group) {
                    $errors["items.{$i}.expense_account_id"] = __('Row :n: choose a difference account of this company that is not a group, or set the stock adjustment account on the company.', ['n' => $n]);
                }
            }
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

        $moves = [];
        $rowOf = [];
        foreach ($rows as $r => $row) {
            $base = ['item_id' => (int) $row->item_id, 'voucher_detail_id' => $row->getKey(), 'expense_account_id' => $row->expense_account_id, 'cost_center_id' => $row->cost_center_id];
            $qty = (string) $row->transfer_qty;
            if ($row->s_warehouse_id) {
                $moves[] = $base + ['warehouse_id' => (int) $row->s_warehouse_id, 'qty' => bcmul($qty, '-1', 6)];
                $rowOf[array_key_last($moves)] = [$r, 'out'];
            }
            if ($row->t_warehouse_id) {
                $in = $base + ['warehouse_id' => (int) $row->t_warehouse_id, 'qty' => $qty];
                $row->s_warehouse_id
                    ? $in['from_move'] = array_key_last($moves)
                    : $in['incoming_rate'] = bcdiv((string) $row->basic_rate, (string) $row->conversion_factor, 9);
                $moves[] = $in;
                $rowOf[array_key_last($moves)] = [$r, 'in'];
            }
        }

        $values = $this->stock->post($document, $company->id, $date, $moves);

        // Rows show what the stock cost; the entry's total is the value moved.
        $lines = [];
        $total = '0';
        foreach ($rows as $r => $row) {
            $out = collect($rowOf)->filter(fn ($v) => $v === [$r, 'out'])->keys()->first();
            $in = collect($rowOf)->filter(fn ($v) => $v === [$r, 'in'])->keys()->first();
            $value = $out !== null ? ltrim($values[$out], '-') : $values[$in];
            $total = bcadd($total, $value, 3);
            DB::table('stock_entry_details')->where('id', $row->getKey())->update([
                'amount' => $value, 'basic_rate' => bccomp((string) $row->qty, '0', 6) ? bcdiv($value, (string) $row->qty, 9) : '0',
            ]);

            if (! $row->expense_account_id || bccomp($value, '0', 3) === 0) {
                continue;
            }
            $incoming = $in !== null && $out === null;
            $remark = $document->remarks ?: null;
            $lines[] = ['account_id' => (int) $company->default_inventory_account_id, 'debit' => $incoming ? $value : '0', 'credit' => $incoming ? '0' : $value, 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $remark];
            $lines[] = ['account_id' => (int) $row->expense_account_id, 'debit' => $incoming ? '0' : $value, 'credit' => $incoming ? $value : '0', 'cost_center_id' => $row->cost_center_id, 'voucher_detail_id' => $row->getKey(), 'remarks' => $remark];
        }
        DB::table('stock_entries')->where('id', $document->getKey())->update(['total_value' => $total]);

        if ($lines) {
            $this->ledger->post($document, $company->id, $date, $lines, auth()->user());
        }
    }

    public function onCancel(Document $document): void
    {
        $this->stock->cancel($document);
        $this->ledger->reverse($document, auth()->user());
    }

    private function factor(object $item, int $uomId): string
    {
        if ($uomId === (int) $item->stock_uom_id) {
            return '1';
        }

        return (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $uomId])->value('conversion_factor') ?? '1');
    }
}

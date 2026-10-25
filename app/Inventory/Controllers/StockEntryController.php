<?php

namespace App\Inventory\Controllers;

use App\Accounting\GeneralLedger;
use App\Inventory\BatchSerial;
use App\Inventory\InventoryDocTypes as T;
use App\Inventory\Labels;
use App\Inventory\StockLedger;
use App\Inventory\Valuation;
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
use Illuminate\Support\Carbon;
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

        $transit = null;
        if ($type === T::TRANSFER && ! empty($data['add_to_transit'])) {
            $transit = ($data['transit_warehouse_id'] ?? null) ?: DB::table('warehouses')->where(['company_id' => $data['company_id'] ?? 0, 'is_transit' => true, 'is_enabled' => true])->orderBy('id')->value('id');
            $data['transit_warehouse_id'] = $transit;
        } else {
            $data['add_to_transit'] = false;
            $data['transit_warehouse_id'] = null;
        }

        foreach ($data['items'] ?? [] as $i => $row) {
            $item = $items->get($row['item_id'] ?? null);
            $row['s_warehouse_id'] = $type === T::RECEIPT ? null : ($row['s_warehouse_id'] ?? null ?: ($data['from_warehouse_id'] ?? null));
            $row['t_warehouse_id'] = $type === T::ISSUE ? null : ($row['t_warehouse_id'] ?? null ?: ($data['to_warehouse_id'] ?? null));
            // Sent through transit: the goods go to the transit warehouse; the row remembers where they are going.
            if ($transit) {
                if ((int) ($row['t_warehouse_id'] ?? 0) !== (int) $transit) {
                    $row['final_warehouse_id'] = $row['t_warehouse_id'];
                }
                $row['t_warehouse_id'] = $transit;
            } else {
                $row['final_warehouse_id'] = null;
            }
            $row['uom_id'] = ($row['uom_id'] ?? null) ?: $item?->stock_uom_id;
            $row['batch_id'] = $item && ! $item->has_batch_no ? null : ($row['batch_id'] ?? null);
            $row['serial_nos'] = $item && ! $item->has_serial_no ? null : (implode("\n", BatchSerial::parse($row['serial_nos'] ?? null)) ?: null);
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
            } elseif ($type !== T::RECEIPT) {
                // What issued or transferred stock cost is worked out on submit (e.g. again after an amend).
                $row['basic_rate'] = null;
                $row['amount'] = null;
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
            if ($item->has_variants) {
                $errors["items.{$i}.item_id"] = __('Row :n: :item is a template; choose one of its variants.', ['n' => $n, 'item' => $item->item_name]);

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

            $errors += $this->batchSerialErrors($i, $item, $row, $data);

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

        $errors += $this->transitErrors($data, $existing, $warehouses);

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Sending through transit, and receiving what was sent. */
    private function transitErrors(array $data, ?Document $existing, $warehouses): array
    {
        $errors = [];
        $companyId = (int) $data['company_id'];

        if (! empty($data['add_to_transit'])) {
            $transit = DB::table('warehouses')->find($data['transit_warehouse_id'] ?? null);
            if (! $transit || ! $transit->is_transit || (int) $transit->company_id !== $companyId) {
                return ['transit_warehouse_id' => __('This company has no in-transit warehouse. Add one (Stock → Warehouse, tick In Transit) or choose it here.')];
            }
            foreach ($data['items'] ?? [] as $i => $row) {
                $final = DB::table('warehouses')->find($row['final_warehouse_id'] ?? null);
                if (! $final || $final->is_transit || $final->is_group || (int) $final->company_id !== $companyId) {
                    $errors["items.{$i}.t_warehouse_id"] = __('Row :n: choose the warehouse the goods are going to (not an in-transit one).', ['n' => $i + 1]);
                } elseif ((int) $final->id === (int) ($row['s_warehouse_id'] ?? 0)) {
                    $errors["items.{$i}.t_warehouse_id"] = __('Row :n: the two warehouses are the same. Choose where the stock goes.', ['n' => $i + 1]);
                }
            }
        }

        $outgoing = filled($data['outgoing_stock_entry_id'] ?? null) ? DB::table('stock_entries')->find($data['outgoing_stock_entry_id']) : null;
        if ($outgoing) {
            foreach ($data['items'] ?? [] as $i => $row) {
                $against = $row['against_detail_id'] ?? (isset($row['id']) ? DB::table('stock_entry_details')->where('id', $row['id'])->value('against_detail_id') : null);
                $sent = $against ? DB::table('stock_entry_details')->where(['id' => $against, 'parent_type' => 'stock_entry', 'parent_id' => $outgoing->id])->first() : null;
                if (! $sent) {
                    $errors["items.{$i}.item_id"] = __('Row :n: this receipt can only hold goods sent with :name. Use the Receive button on that transfer.', ['n' => $i + 1, 'name' => $outgoing->name]);

                    continue;
                }
                if ((int) $row['item_id'] !== (int) $sent->item_id || (int) ($row['s_warehouse_id'] ?? 0) !== (int) $outgoing->transit_warehouse_id) {
                    $errors["items.{$i}.item_id"] = __('Row :n: it must take the same item out of the transit warehouse it was sent to.', ['n' => $i + 1]);

                    continue;
                }
                $left = bcsub((string) $sent->transfer_qty, (string) $sent->received_qty, 6);
                if (bccomp((string) ($row['transfer_qty'] ?? '0'), $left, 6) > 0) {
                    $errors["items.{$i}.qty"] = __('Row :n: only :left :uom of this item are still on the road.', ['n' => $i + 1, 'left' => rtrim(rtrim($left, '0'), '.'), 'uom' => DB::table('uoms')->join('items', 'items.stock_uom_id', '=', 'uoms.id')->where('items.id', $sent->item_id)->value('uom_name')]);
                }
            }
        }

        return $errors;
    }

    /** Batch and serial numbers of one row (spec §6.2). */
    private function batchSerialErrors(int $i, object $item, array $row, array $data): array
    {
        $n = $i + 1;
        $date = Carbon::parse($data['posting_date'])->toDateString();
        $qty = bcadd((string) ($row['transfer_qty'] ?? '0'), '0', 6);
        $from = $row['s_warehouse_id'] ?? null;
        $errors = [];
        $tool = app(BatchSerial::class);

        if ($item->has_batch_no) {
            $batch = DB::table('batches')->find($row['batch_id'] ?? null);
            if (! $batch || (int) $batch->item_id !== (int) $item->id || ! $batch->is_enabled) {
                return ["items.{$i}.batch_id" => __('Row :n: :item uses batch numbers; choose its batch.', ['n' => $n, 'item' => $item->item_name])];
            }
            if ($from && $batch->expiry_date && $batch->expiry_date < $date) {
                $errors["items.{$i}.batch_id"] = __('Row :n: batch :batch expired on :date, so it can\'t be issued or transferred.', ['n' => $n, 'batch' => $batch->batch_no, 'date' => $batch->expiry_date]);
            } elseif ($from && bccomp($left = $tool->batchQty($batch->id, (int) $from, $date), $qty, 6) < 0) {
                $errors["items.{$i}.qty"] = __('Row :n: batch :batch has only :left in :warehouse on :date.', [
                    'n' => $n, 'batch' => $batch->batch_no, 'left' => rtrim(rtrim($left, '0'), '.') ?: '0', 'warehouse' => DB::table('warehouses')->where('id', $from)->value('warehouse_name'), 'date' => $date,
                ]);
            }
        }

        if ($item->has_serial_no) {
            $serials = BatchSerial::parse($row['serial_nos'] ?? null);
            if (bccomp((string) count($serials), $qty, 6) !== 0) {
                return $errors + ["items.{$i}.serial_nos" => __('Row :n: :item uses serial numbers: enter :qty, one per line (there are :count).', ['n' => $n, 'item' => $item->item_name, 'qty' => rtrim(rtrim($qty, '0'), '.'), 'count' => count($serials)])];
            }
            if (count($serials) !== count(array_unique($serials))) {
                return $errors + ["items.{$i}.serial_nos" => __('Row :n: a serial number is listed twice.', ['n' => $n])];
            }
            foreach ($serials as $serial) {
                $id = DB::table('serial_nos')->where(['item_id' => $item->id, 'serial_no' => $serial])->value('id');
                $at = $id ? $tool->serialAt((int) $id, $date) : ['warehouse_id' => null, 'moves_later' => false];
                $problem = match (true) {
                    $at['moves_later'] => __(':serial has movements after :date; enter this one later or cancel those first.', ['serial' => $serial, 'date' => $date]),
                    $from && ! $id => __(':serial isn\'t a serial number of this item.', ['serial' => $serial]),
                    $from && $at['warehouse_id'] !== (int) $from => __(':serial isn\'t in :warehouse on :date.', ['serial' => $serial, 'warehouse' => DB::table('warehouses')->where('id', $from)->value('warehouse_name'), 'date' => $date]),
                    ! $from && $at['warehouse_id'] !== null => __(':serial is already in stock (:warehouse).', ['serial' => $serial, 'warehouse' => DB::table('warehouses')->where('id', $at['warehouse_id'])->value('warehouse_name')]),
                    default => null,
                };
                if ($problem) {
                    return $errors + ["items.{$i}.serial_nos" => __('Row :n:', ['n' => $n]).' '.$problem];
                }
            }
        }

        return $errors;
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
            $base = ['item_id' => (int) $row->item_id, 'voucher_detail_id' => $row->getKey(), 'expense_account_id' => $row->expense_account_id, 'cost_center_id' => $row->cost_center_id, 'batch_id' => $row->batch_id];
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
        $this->recordBatchesAndSerials($document, $rows);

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

        if ($document->add_to_transit) {
            DB::table('stock_entries')->where('id', $document->getKey())->update(['transit_status' => 'In Transit']);
        }
        $this->receive($document, 1);
    }

    public function beforeCancel(Document $document): void
    {
        if ($document->add_to_transit) {
            $receipts = DB::table('stock_entries')->where(['outgoing_stock_entry_id' => $document->getKey(), 'docstatus' => 1])->pluck('name');
            if ($receipts->isNotEmpty()) {
                throw ValidationException::withMessages(['docstatus' => __('Goods from this transfer were already received (:names). Cancel those receipts first.', ['names' => $receipts->join(', ')])]);
            }
        }
    }

    public function onCancel(Document $document): void
    {
        $this->stock->cancel($document);
        $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $document->getKey()]);
        app(BatchSerial::class)->cancel((clone $sles)->pluck('id')->all());
        $this->checkBatches((clone $sles)->whereNotNull('batch_id')->get(['batch_id', 'warehouse_id']));
        $this->ledger->reverse($document, auth()->user());
        $this->receive($document, -1);
    }

    /** Serial movements for each row, then no batch may go below zero anywhere. */
    private function recordBatchesAndSerials(Document $document, $rows): void
    {
        $sles = DB::table('stock_ledger_entries')->where(['voucher_type' => 'stock_entry', 'voucher_id' => $document->getKey(), 'is_cancelled' => false])->orderBy('id')->get();
        foreach ($rows as $row) {
            if ($serials = BatchSerial::parse($row->serial_nos)) {
                foreach ($sles->where('voucher_detail_id', $row->getKey())->sortBy(fn ($sle) => (float) $sle->actual_qty) as $sle) {
                    app(BatchSerial::class)->move($sle, $serials, (int) $row->item_id, $row->batch_id ? (int) $row->batch_id : null);
                }
            }
        }
        $this->checkBatches($sles->whereNotNull('batch_id'));
    }

    private function checkBatches($pairs): void
    {
        foreach (collect($pairs)->unique(fn ($p) => $p->batch_id.'-'.$p->warehouse_id) as $pair) {
            if ($short = app(BatchSerial::class)->firstShortage((int) $pair->batch_id, (int) $pair->warehouse_id)) {
                throw ValidationException::withMessages(['items' => __('Batch :batch would go below zero in :warehouse on :date (after :voucher). Issue from another batch, or date this later.', [
                    'batch' => DB::table('batches')->where('id', $pair->batch_id)->value('batch_no'), 'warehouse' => DB::table('warehouses')->where('id', $pair->warehouse_id)->value('warehouse_name'),
                    'date' => $short['date'], 'voucher' => $short['voucher'],
                ])]);
            }
        }
    }

    /** A receipt from transit adds (or, cancelled, removes) what arrived on the sending rows, and updates their status. */
    private function receive(Document $document, int $sign): void
    {
        if (! $document->outgoing_stock_entry_id) {
            return;
        }

        foreach ($this->documents->rows($document, 'items') as $row) {
            $against = DB::table('stock_entry_details')->where('id', $row->getKey())->value('against_detail_id');
            if ($against) {
                $sent = DB::table('stock_entry_details')->where('id', $against)->lockForUpdate()->first();
                $received = bcadd((string) $sent->received_qty, bcmul((string) $row->transfer_qty, (string) $sign, 6), 6);
                if (bccomp($received, (string) $sent->transfer_qty, 6) > 0) {
                    throw ValidationException::withMessages(['items' => __('More would be received than was sent. Someone else may have received these goods already; reload and check.')]);
                }
                DB::table('stock_entry_details')->where('id', $against)->update(['received_qty' => $received]);
            }
        }

        $rows = DB::table('stock_entry_details')->where(['parent_type' => 'stock_entry', 'parent_id' => $document->outgoing_stock_entry_id])->get();
        $sent = $rows->reduce(fn (string $s, $r) => bcadd($s, (string) $r->transfer_qty, 6), '0');
        $received = $rows->reduce(fn (string $s, $r) => bcadd($s, (string) $r->received_qty, 6), '0');
        DB::table('stock_entries')->where('id', $document->outgoing_stock_entry_id)->update(['transit_status' => match (true) {
            bccomp($received, '0', 6) === 0 => 'In Transit',
            bccomp($received, $sent, 6) >= 0 => 'Received',
            default => 'Partly Received',
        }]);
    }

    public function actions(): array
    {
        return [new DocumentAction(
            name: 'printLabels',
            label: __('Print labels'),
            icon: 'heroicon-o-qr-code',
            visible: fn (Document $d) => $d->docstatus === DocStatus::Submitted && $d->stock_entry_type !== T::ISSUE,
            // One label per piece received; items counted in decimals (kilograms ...) get one label per row.
            handler: fn (Document $d, User $user, array $data) => Labels::url($this->documents->rows($d, 'items')->map(fn ($r) => [
                (int) $r->item_id, bccomp((string) $r->transfer_qty, bcadd((string) $r->transfer_qty, '0', 0), 6) === 0 ? max(1, (int) $r->transfer_qty) : 1,
            ])->values()->all(), $data),
            success: __('The labels open in a new tab.'),
            form: Labels::form(withQuantity: false),
        ), new DocumentAction(
            name: 'receive',
            label: __('Receive'),
            icon: 'heroicon-o-inbox-arrow-down',
            visible: fn (Document $d, User $user) => $d->docstatus === DocStatus::Submitted && $d->add_to_transit
                && in_array($d->transit_status, ['In Transit', 'Partly Received'], true)
                && app(Permissions::class)->can($user, DocType::named('stock_entry'), PermissionType::Create),
            handler: fn (Document $d, User $user) => $this->makeReceipt($d, $user),
            success: __('Receipt created as a draft. Check the quantities that arrived, then submit it.'),
        )];
    }

    /** A draft transfer from transit to each row's final warehouse, for what is still on the road. */
    public function makeReceipt(Document $sent, User $user): Document
    {
        return DB::transaction(function () use ($sent, $user) {
            $rows = DB::table('stock_entry_details')->where(['parent_type' => 'stock_entry', 'parent_id' => $sent->getKey()])->orderBy('idx')->get()
                ->filter(fn ($r) => bccomp((string) $r->transfer_qty, (string) $r->received_qty, 6) > 0)->values();
            $items = DB::table('items')->whereIn('id', $rows->pluck('item_id'))->get()->keyBy('id');

            $receipt = $this->documents->create(DocType::named('stock_entry'), [
                'stock_entry_type' => T::TRANSFER, 'company_id' => $sent->company_id, 'posting_date' => now()->toDateString(),
                'from_warehouse_id' => $sent->transit_warehouse_id,
                'remarks' => __('Goods received from :name', ['name' => $sent->name]),
                'items' => $rows->map(fn ($r) => [
                    'item_id' => $r->item_id, 's_warehouse_id' => $sent->transit_warehouse_id, 't_warehouse_id' => $r->final_warehouse_id,
                    'qty' => bcsub((string) $r->transfer_qty, (string) $r->received_qty, 6), 'uom_id' => $items->get($r->item_id)->stock_uom_id,
                ])->all(),
            ], $user);

            DB::table('stock_entries')->where('id', $receipt->getKey())->update(['outgoing_stock_entry_id' => $sent->getKey()]);
            foreach ($this->documents->rows($receipt, 'items')->values() as $i => $row) {
                DB::table('stock_entry_details')->where('id', $row->getKey())->update(['against_detail_id' => $rows[$i]->id]);
            }

            return $receipt->refresh();
        });
    }

    private function factor(object $item, int $uomId): string
    {
        if ($uomId === (int) $item->stock_uom_id) {
            return '1';
        }

        return (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $uomId])->value('conversion_factor') ?? '1');
    }
}

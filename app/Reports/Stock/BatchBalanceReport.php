<?php

namespace App\Reports\Stock;

use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Quantity of each batch per warehouse on a date, with its expiry (spec §6.2). */
class BatchBalanceReport extends StockReport
{
    public static function key(): string
    {
        return 'batch-balance';
    }

    public function label(): string
    {
        return __('Batch Balance');
    }

    public function description(): string
    {
        return __('How much of each batch is in each warehouse, and when it expires.');
    }

    public function orientation(): string
    {
        return 'P';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            DatePicker::make('to_date')->label(__('As of'))->required()->live(onBlur: true),
            $this->warehouseField(),
            $this->itemField(),
        ];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'to_date' => now()->toDateString(), 'warehouse_id' => null, 'item_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $date = Carbon::parse($filters['to_date'] ?? now())->toDateString();
        $warehouses = $this->warehouses($company->id, $filters['warehouse_id'] ?? null);

        $rows = DB::table('stock_ledger_entries as e')
            ->join('batches as b', 'b.id', '=', 'e.batch_id')->join('items', 'items.id', '=', 'e.item_id')
            ->join('warehouses as w', 'w.id', '=', 'e.warehouse_id')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->where(['e.company_id' => $company->id, 'e.is_cancelled' => false])->where('e.posting_date', '<=', $date)
            ->when($warehouses !== null, fn ($q) => $q->whereIn('e.warehouse_id', $warehouses))
            ->when(filled($filters['item_id'] ?? null), fn ($q) => $q->where('e.item_id', $filters['item_id']))
            ->groupBy('items.id', 'items.name', 'items.item_name', 'b.batch_no', 'b.expiry_date', 'w.warehouse_name', 'uoms.uom_name')
            ->havingRaw('sum(e.actual_qty) <> 0')
            ->orderByRaw('b.expiry_date nulls last')->orderBy('items.name')->orderBy('b.batch_no')
            ->selectRaw('items.id as item_id, items.name as code, items.item_name, b.batch_no, b.expiry_date, w.warehouse_name, uoms.uom_name, sum(e.actual_qty) as qty')
            ->get();

        $out = $rows->map(fn ($r) => [
            'item' => $r->code.' · '.$r->item_name, 'batch' => $r->batch_no, 'warehouse' => $r->warehouse_name,
            'qty' => self::qty((string) $r->qty).' '.$r->uom_name, 'in_units' => $this->inUnits((int) $r->item_id, (string) $r->qty, $r->uom_name),
            'expiry' => $r->expiry_date ? (string) $r->expiry_date : null,
            'days' => $r->expiry_date ? (string) (int) Carbon::parse($date)->diffInDays(Carbon::parse($r->expiry_date), false) : null,
            '_bold' => $r->expiry_date && $r->expiry_date < $date,
        ])->all();

        return new ReportResult(
            columns: self::withUnitsColumn([
                ['key' => 'item', 'label' => __('Item')],
                ['key' => 'batch', 'label' => __('Batch')],
                ['key' => 'warehouse', 'label' => __('Warehouse')],
                ['key' => 'qty', 'label' => __('Quantity')],
                ['key' => 'expiry', 'label' => __('Expires'), 'type' => 'date'],
                ['key' => 'days', 'label' => __('Days Left')],
            ], $out, 'qty'),
            rows: $out,
            subtitle: $company->name.' · '.__('As of :date', ['date' => $date]),
        );
    }
}

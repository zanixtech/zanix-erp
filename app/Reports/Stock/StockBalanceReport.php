<?php

namespace App\Reports\Stock;

use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** How much of each item is in each warehouse on a date, and what it is worth (spec §6.2). */
class StockBalanceReport extends StockReport
{
    public static function key(): string
    {
        return 'stock-balance';
    }

    public function label(): string
    {
        return __('Stock Balance');
    }

    public function description(): string
    {
        return __('Quantity and value of each item in each warehouse on a date.');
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

        // The last movement on or before the date per item and warehouse carries the balance.
        $last = DB::table('stock_ledger_entries')->where(['company_id' => $company->id, 'is_cancelled' => false])->where('posting_date', '<=', $date)
            ->when($warehouses !== null, fn ($q) => $q->whereIn('warehouse_id', $warehouses))
            ->when(filled($filters['item_id'] ?? null), fn ($q) => $q->where('item_id', $filters['item_id']))
            ->selectRaw('distinct on (item_id, warehouse_id) item_id, warehouse_id, qty_after_transaction, valuation_rate, stock_value')
            ->orderBy('item_id')->orderBy('warehouse_id')->orderByDesc('posting_date')->orderByDesc('id');

        $rows = DB::query()->fromSub($last, 'b')
            ->join('items', 'items.id', '=', 'b.item_id')->join('warehouses', 'warehouses.id', '=', 'b.warehouse_id')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->whereRaw('(b.qty_after_transaction <> 0 or b.stock_value <> 0)')
            ->orderBy('items.name')->orderBy('warehouses.warehouse_name')
            ->get(['items.name as code', 'items.item_name', 'warehouses.warehouse_name', 'uoms.uom_name', 'b.qty_after_transaction', 'b.valuation_rate', 'b.stock_value']);

        $total = '0';
        $out = [];
        foreach ($rows as $r) {
            $total = bcadd($total, (string) $r->stock_value, 3);
            $out[] = [
                'item' => $r->code.' · '.$r->item_name, 'warehouse' => $r->warehouse_name,
                'qty' => self::qty((string) $r->qty_after_transaction), 'uom' => $r->uom_name,
                'rate' => (string) $r->valuation_rate, 'value' => (string) $r->stock_value,
            ];
        }

        return new ReportResult(
            columns: [
                ['key' => 'item', 'label' => __('Item')],
                ['key' => 'warehouse', 'label' => __('Warehouse')],
                ['key' => 'qty', 'label' => __('Quantity')],
                ['key' => 'uom', 'label' => __('Unit')],
                ['key' => 'rate', 'label' => __('Valuation Rate'), 'type' => 'currency'],
                ['key' => 'value', 'label' => __('Value'), 'type' => 'currency'],
            ],
            rows: $out,
            totals: ['item' => __('Total'), 'value' => $total],
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            subtitle: $company->name.' · '.__('As of :date', ['date' => $date]),
        );
    }
}

<?php

namespace App\Reports\Stock;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\DocType;
use App\Models\User;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/** Every stock movement in a period, with the balance after it (spec §6.2). */
class StockLedgerReport extends StockReport
{
    public const SCREEN_LIMIT = 1000;

    public static function key(): string
    {
        return 'stock-ledger';
    }

    public function label(): string
    {
        return __('Stock Ledger');
    }

    public function description(): string
    {
        return __('Every stock movement in a period, with the quantity and value after it.');
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), ...$this->dateFields(), $this->warehouseField(), $this->itemField()];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['warehouse_id' => null, 'item_id' => null];
    }

    public function run(array $filters, User $user, ?int $limit = self::SCREEN_LIMIT): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $warehouses = $this->warehouses($company->id, $filters['warehouse_id'] ?? null);

        $query = DB::table('stock_ledger_entries as e')
            ->join('items', 'items.id', '=', 'e.item_id')->join('warehouses', 'warehouses.id', '=', 'e.warehouse_id')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->where(['e.company_id' => $company->id, 'e.is_cancelled' => false])->whereBetween('e.posting_date', [$from, $to])
            ->when($warehouses !== null, fn ($q) => $q->whereIn('e.warehouse_id', $warehouses))
            ->when(filled($filters['item_id'] ?? null), fn ($q) => $q->where('e.item_id', $filters['item_id']));
        $count = (clone $query)->count();
        $docTypes = DocType::query()->get()->keyBy('name');

        $rows = [];
        foreach ($query->orderBy('e.posting_date')->orderBy('e.id')->when($limit, fn ($q) => $q->limit($limit))
            ->get(['e.*', 'items.name as code', 'items.item_name', 'warehouses.warehouse_name', 'uoms.uom_name']) as $e) {
            $in = bccomp((string) $e->actual_qty, '0', 6) > 0;
            $rows[] = [
                'posting_date' => (string) $e->posting_date,
                'item' => $e->code.' · '.$e->item_name,
                'warehouse' => $e->warehouse_name,
                'in' => $in ? self::qty((string) $e->actual_qty) : null,
                'out' => $in ? null : self::qty(ltrim((string) $e->actual_qty, '-')),
                'balance' => self::qty((string) $e->qty_after_transaction).' '.$e->uom_name,
                'in_units' => $this->inUnits((int) $e->item_id, (string) $e->qty_after_transaction, $e->uom_name),
                'rate' => (string) $e->valuation_rate,
                'value_change' => (string) $e->stock_value_difference,
                'value' => (string) $e->stock_value,
                'voucher' => $e->voucher_no,
                'voucher_type' => $docTypes->get($e->voucher_type)?->displayLabel(),
                '_url' => EditDocument::getUrl(['doctype' => $e->voucher_type, 'id' => $e->voucher_id]),
            ];
        }

        return new ReportResult(
            columns: self::withUnitsColumn([
                ['key' => 'posting_date', 'label' => __('Date'), 'type' => 'date'],
                ['key' => 'item', 'label' => __('Item')],
                ['key' => 'warehouse', 'label' => __('Warehouse')],
                ['key' => 'in', 'label' => __('In')],
                ['key' => 'out', 'label' => __('Out')],
                ['key' => 'balance', 'label' => __('Balance')],
                ['key' => 'rate', 'label' => __('Valuation Rate'), 'type' => 'currency'],
                ['key' => 'value_change', 'label' => __('Value Change'), 'type' => 'currency'],
                ['key' => 'value', 'label' => __('Value After'), 'type' => 'currency'],
                ['key' => 'voucher', 'label' => __('Document')],
                ['key' => 'voucher_type', 'label' => __('Type')],
            ], $rows, 'balance', __('Balance in Other Units')),
            rows: $rows,
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: $limit && $count > $limit ? [__('Showing the first :limit of :count movements. Narrow the filters, or export to see them all.', ['limit' => number_format($limit), 'count' => number_format($count)])] : [],
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }

    public function export(array $filters, User $user): ReportResult
    {
        return $this->run($filters, $user, limit: null);
    }
}

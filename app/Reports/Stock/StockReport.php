<?php

namespace App\Reports\Stock;

use App\Metadata\LinkOptions;
use App\Reports\Accounting\AccountingReport;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\DB;

/** Shared filters for stock reports: company, warehouse (a group includes its warehouses), item. */
abstract class StockReport extends AccountingReport
{
    public function docType(): string
    {
        return 'item';
    }

    protected function warehouseField(): Select
    {
        return Select::make('warehouse_id')->label(__('Warehouse'))->live()->searchable()
            ->options(fn (Get $get) => DB::table('warehouses')->where('company_id', $get('company_id'))->orderBy('warehouse_name')->pluck('warehouse_name', 'id')->all())
            ->helperText(__('A group includes every warehouse inside it.'));
    }

    protected function itemField(): Select
    {
        return Select::make('item_id')->label(__('Item'))->live()->searchable()
            ->getSearchResultsUsing(fn (?string $search) => app(LinkOptions::class)->search('item', $search))
            ->getOptionLabelUsing(fn ($value) => app(LinkOptions::class)->label('item', $value));
    }

    /** @return list<int>|null the warehouse and those inside it */
    protected function warehouses(int $companyId, mixed $warehouseId): ?array
    {
        if (blank($warehouseId)) {
            return null;
        }
        $children = DB::table('warehouses')->where('company_id', $companyId)->get(['id', 'parent_warehouse_id'])->groupBy('parent_warehouse_id');
        $ids = [];
        $walk = function (int $id) use (&$walk, &$ids, $children) {
            $ids[] = $id;
            foreach ($children->get($id, []) as $child) {
                $walk($child->id);
            }
        };
        $walk((int) $warehouseId);

        return $ids;
    }

    protected static function qty(string $qty): string
    {
        $qty = bcadd($qty, '0', 6);

        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    /** @var array<int, list<array{0: string, 1: string}>> item id => [unit name, conversion factor], biggest first */
    private array $units = [];

    /**
     * A quantity in the item's own bigger units, e.g. 1251 Unit with Box = 24 → "52 Box, 3 Unit";
     * null when the item has no other units (the plain quantity says it all).
     */
    protected function inUnits(int $itemId, string $qty, string $stockUnit): ?string
    {
        $this->units[$itemId] ??= DB::table('item_uoms')->join('uoms', 'uoms.id', '=', 'item_uoms.uom_id')
            ->where(['item_uoms.parent_type' => 'item', 'item_uoms.parent_id' => $itemId])->where('item_uoms.conversion_factor', '>', 1)
            ->orderByDesc('item_uoms.conversion_factor')->get(['uoms.uom_name', 'item_uoms.conversion_factor'])
            ->map(fn ($u) => [$u->uom_name, (string) $u->conversion_factor])->all();
        if ($this->units[$itemId] === []) {
            return null;
        }

        $sign = bccomp($qty, '0', 6) < 0 ? '-' : ''; // never "-0"
        $left = ltrim(bcadd($qty, '0', 6), '-');
        $parts = [];
        foreach ($this->units[$itemId] as [$unit, $factor]) {
            $whole = bcdiv($left, $factor, 0);
            if (bccomp($whole, '0', 0) > 0) {
                $parts[] = $whole.' '.$unit;
                $left = bcsub($left, bcmul($whole, $factor, 6), 6);
            }
        }
        if (bccomp($left, '0', 6) > 0 || $parts === []) {
            $parts[] = self::qty($left).' '.$stockUnit;
        }

        return $sign.implode(', ', $parts);
    }

    /**
     * The "In Other Units" column, placed after $after, when any row has a value for it.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    protected static function withUnitsColumn(array $columns, array $rows, string $after, string $label = ''): array
    {
        if (! collect($rows)->contains(fn ($r) => filled($r['in_units'] ?? null))) {
            return $columns;
        }
        $at = array_search($after, array_column($columns, 'key'), true);
        array_splice($columns, $at === false ? count($columns) : $at + 1, 0, [['key' => 'in_units', 'label' => $label ?: __('In Other Units')]]);

        return $columns;
    }
}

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
}

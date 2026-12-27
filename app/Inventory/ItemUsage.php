<?php

namespace App\Inventory;

use App\Metadata\FieldType;
use App\Models\DocType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where items are used: every document and record whose fields point at them, from metadata, so a
 * new doc type counts by itself. Not counted: their prices (they go with the item) and their variants.
 */
final class ItemUsage
{
    private const NOT_COUNTED = ['item', 'item_price'];

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, int>> item id => label of what uses it => how many; items not used are left out
     */
    public function of(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $types = DocType::query()->with('fields')->get();
        $query = null;
        foreach ($types as $type) {
            if (in_array($type->name, self::NOT_COUNTED, true)) {
                continue;
            }
            foreach ($type->fields->filter(fn ($f) => $f->fieldtype === FieldType::Link && $f->linkTarget() === 'item') as $field) {
                $rows = DB::table($type->table_name)->whereIn($field->fieldname, $ids)
                    ->selectRaw($type->is_child ? "{$field->fieldname} as item_id, parent_type as used_by, parent_id as used_id" : "{$field->fieldname} as item_id, ?::text as used_by, id as used_id", $type->is_child ? [] : [$type->name]);
                $query = $query ? $query->union($rows) : $rows;
            }
        }

        $labels = $types->keyBy('name');
        $used = ($query ? DB::query()->fromSub($query, 'u')->groupBy('item_id', 'used_by')->selectRaw('item_id, used_by, count(*) as times')->orderByDesc('times')->get() : new Collection)
            ->groupBy('item_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$labels->get($r->used_by)?->displayLabel() ?? $r->used_by => (int) $r->times])->all())->all();

        // Movements no document above accounts for still keep the item.
        foreach (DB::table('stock_ledger_entries')->whereIn('item_id', array_diff($ids, array_keys($used)))->groupBy('item_id')->selectRaw('item_id, count(*) as times')->get() as $moved) {
            $used[$moved->item_id] = [__('Stock movements') => (int) $moved->times];
        }

        return $used;
    }

    /** @param  array<string, int>  $uses  "Sales Invoice (3), Stock Entry (1)" */
    public static function describe(array $uses): string
    {
        return implode(', ', array_map(fn (string $label, int $times) => "{$label} ({$times})", array_keys($uses), $uses));
    }
}

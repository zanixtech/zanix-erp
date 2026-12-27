<?php

namespace App\Inventory;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An item's other units (Set = 6) reach its variants (Aga, 2026-12-27): a new variant starts with them,
 * and one added to the main item later is added to the variants it already has. A corrected quantity
 * follows too, except on a variant that was given its own. A unit removed from the main item stays on
 * the variants, which may have prices and barcodes for it.
 */
final class VariantUnits
{
    public function __construct(private readonly DocumentService $documents) {}

    /** @return array<int, string> unit => how many stock units it holds */
    public static function of(int $itemId): array
    {
        return self::factors(DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $itemId])->orderBy('idx')->get(['uom_id', 'conversion_factor']));
    }

    /**
     * A new variant's units: its own, then the main item's it doesn't have.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function withMainItems(array $rows, int $mainId, int $stockUomId): array
    {
        if ((int) DB::table('items')->where('id', $mainId)->value('stock_uom_id') !== $stockUomId) {
            return $rows; // its units count something else
        }
        $have = array_map(fn ($r) => (int) ($r['uom_id'] ?? 0), $rows);
        foreach (self::of($mainId) as $uom => $factor) {
            if (! in_array($uom, $have, true) && $uom !== $stockUomId) {
                $rows[] = ['uom_id' => $uom, 'conversion_factor' => $factor];
            }
        }

        return $rows;
    }

    /** After the main item is saved. @param list<array<string, mixed>> $before its unit rows until now */
    public function follow(Document $main, array $before, ?User $user): void
    {
        $old = self::factors($before);
        $new = self::of((int) $main->getKey());
        if ($new === []) {
            return;
        }

        $variants = Document::for(DocType::named('item'))->newQuery()->where(['variant_of_id' => $main->getKey(), 'stock_uom_id' => $main->stock_uom_id])->orderBy('id')->get();
        foreach ($variants as $variant) {
            $rows = $this->documents->rows($variant, 'uoms')->map(fn ($r) => ['id' => $r->getKey(), 'uom_id' => (int) $r->uom_id, 'conversion_factor' => (string) $r->conversion_factor])->all();
            $changed = self::withMainItems($rows, (int) $main->getKey(), (int) $variant->stock_uom_id);
            foreach ($changed as $i => $row) {
                $uom = (int) $row['uom_id'];
                if (isset($old[$uom], $new[$uom]) && bccomp($old[$uom], $new[$uom], 9) !== 0 && bccomp($row['conversion_factor'], $old[$uom], 9) === 0) {
                    $changed[$i]['conversion_factor'] = $new[$uom];
                }
            }
            if ($changed === $rows) {
                continue;
            }
            try {
                $this->documents->update($variant, ['uoms' => $changed], $user);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['uoms' => __('The variant :code couldn\'t get these units: :error', ['code' => $variant->name, 'error' => collect($e->errors())->flatten()->first()])]);
            }
        }
    }

    /** @return array<int, string> */
    private static function factors(iterable $rows): array
    {
        return collect($rows)->mapWithKeys(fn ($r) => [(int) data_get($r, 'uom_id') => bcadd((string) data_get($r, 'conversion_factor'), '0', 9)])->all();
    }
}

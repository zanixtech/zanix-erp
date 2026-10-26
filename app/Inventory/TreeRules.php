<?php

namespace App\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared rules for trees (item groups, warehouses): the parent is a group, no loops, a group with children stays a group. */
final class TreeRules
{
    public static function check(string $table, string $parentColumn, array $data, ?int $id, string $what, ?callable $sameScope = null): void
    {
        $parentId = filled($data[$parentColumn] ?? null) ? (int) $data[$parentColumn] : null;

        if ($parentId) {
            $parent = DB::table($table)->find($parentId);
            if (! $parent || ! $parent->is_group || ($sameScope && ! $sameScope($parent))) {
                throw ValidationException::withMessages([$parentColumn => __('The parent must be a group :what.', ['what' => $what])]);
            }
            for ($at = $parentId, $guard = 0; $at && $guard < 50; $at = DB::table($table)->where('id', $at)->value($parentColumn), $guard++) {
                if ($id && $at === $id) {
                    throw ValidationException::withMessages([$parentColumn => __('This would put the :what inside itself. Choose a parent outside it.', ['what' => $what])]);
                }
            }
        }

        if ($id && empty($data['is_group']) && DB::table($table)->where($parentColumn, $id)->exists()) {
            throw ValidationException::withMessages(['is_group' => __('This :what still holds others, so it must stay a group. Move them first.', ['what' => $what])]);
        }
    }
}

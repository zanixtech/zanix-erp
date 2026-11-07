<?php

namespace App\ErpNext;

use Illuminate\Support\Facades\DB;

/** Which ERPNext record became which Zanix record (tenant table erpnext_links). */
class Links
{
    /** @var array<string, array<string, int>> doctype => ERPNext name => Zanix id */
    private array $cache = [];

    public function put(string $doctype, string $erpnextName, int $zanixId): int
    {
        DB::table('erpnext_links')->upsert([['doctype' => $doctype, 'erpnext_name' => $erpnextName, 'zanix_id' => $zanixId, 'created_at' => now(), 'updated_at' => now()]],
            ['doctype', 'erpnext_name'], ['zanix_id', 'updated_at']);

        return $this->cache[$doctype][$erpnextName] = $zanixId;
    }

    public function get(string $doctype, ?string $erpnextName): ?int
    {
        if ($erpnextName === null || $erpnextName === '') {
            return null;
        }
        $this->cache[$doctype] ??= DB::table('erpnext_links')->where('doctype', $doctype)->pluck('zanix_id', 'erpnext_name')->map(fn ($id) => (int) $id)->all();

        return $this->cache[$doctype][$erpnextName] ?? null;
    }

    public function has(string $doctype, string $erpnextName): bool
    {
        return $this->get($doctype, $erpnextName) !== null;
    }
}

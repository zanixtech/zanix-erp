<?php

namespace App\ErpNext;

use Illuminate\Support\Facades\DB;

/** Which ERPNext record became which Zanix record (tenant table erpnext_links). */
class Links
{
    /** Zanix doctype => the key its ERPNext documents are linked under. */
    private const DOCUMENTS = [
        'sales_invoice' => 'Sales Invoice', 'sales_return' => 'Sales Invoice Return', 'purchase_invoice' => 'Purchase Invoice', 'purchase_return' => 'Purchase Invoice Return',
        'payment_entry' => 'Payment Entry', 'journal_entry' => 'Journal Entry', 'stock_entry' => 'Stock Entry', 'stock_reconciliation' => 'Stock Reconciliation',
        'year_closing' => 'Period Closing Voucher',
    ];

    /** Imported documents Zanix can cancel: their stock movements carry their accounts, so what came after is re-costed in the books (Aga, 2026-12-16). */
    private const CANCELLABLE = ['sales_invoice'];

    /** A document brought over from ERPNext. */
    public static function imported(string $doctype, int $id): bool
    {
        return isset(self::DOCUMENTS[$doctype]) && DB::table('erpnext_links')->where(['doctype' => self::DOCUMENTS[$doctype], 'zanix_id' => $id])->exists();
    }

    /** A document brought over from ERPNext that is kept exactly as it was there, so it isn't cancelled in Zanix. */
    public static function locked(string $doctype, int $id): bool
    {
        return ! in_array($doctype, self::CANCELLABLE, true) && self::imported($doctype, $id);
    }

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

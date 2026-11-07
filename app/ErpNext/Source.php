<?php

namespace App\ErpNext;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A copy of a customer's ERPNext database (spec §9.4: versions 15 and 16),
 * restored into MariaDB from its backup. Read only: nothing is ever written
 * back. One company per import.
 */
class Source
{
    public const CONNECTION = 'erpnext';

    private ?object $companyRow = null;

    public function __construct(private readonly Connection $db, public readonly ?string $company = null) {}

    /** The restored copy in a MariaDB database. */
    public static function connect(string $database, string $host = '127.0.0.1', int $port = 3306, string $username = 'root', string $password = '', ?string $company = null): self
    {
        config(['database.connections.'.self::CONNECTION => array_merge(config('database.connections.'.self::CONNECTION), compact('database', 'host', 'port', 'username', 'password'))]);
        DB::purge(self::CONNECTION);

        return new self(DB::connection(self::CONNECTION), $company);
    }

    /** A doctype's table, e.g. table('Sales Invoice') reads `tabSales Invoice`. */
    public function table(string $doctype): Builder
    {
        return $this->db->table('tab'.$doctype);
    }

    public function has(string $doctype): bool
    {
        return $this->db->getSchemaBuilder()->hasTable('tab'.$doctype);
    }

    /** A value from a Single doctype, e.g. single('Stock Settings', 'valuation_method'). */
    public function single(string $doctype, string $field): ?string
    {
        return $this->table('Singles')->where(['doctype' => $doctype, 'field' => $field])->value('value');
    }

    /** ERPNext and Frappe versions, e.g. ['frappe' => '15.108.0', 'erpnext' => '15.108.3']. */
    public function versions(): array
    {
        return $this->table('Installed Application')->pluck('app_version', 'app_name')->all();
    }

    /** The company to import: the one asked for, or the only one. */
    public function companyRow(): object
    {
        if ($this->companyRow) {
            return $this->companyRow;
        }
        $companies = $this->table('Company')->get();
        $row = $this->company ? $companies->firstWhere('name', $this->company) : ($companies->count() === 1 ? $companies->first() : null);

        if (! $row) {
            throw new RuntimeException($this->company
                ? "There is no company \"{$this->company}\" in this ERPNext. Companies: ".$companies->pluck('name')->implode(', ').'.'
                : 'This ERPNext has several companies ('.$companies->pluck('name')->implode(', ').'). Say which one with --company.');
        }

        return $this->companyRow = $row;
    }

    /** Rows of a tree doctype (accounts, groups, warehouses…), parents before children. */
    public function tree(string $doctype, ?string $company = null): Collection
    {
        return $this->table($doctype)->when($company, fn ($q) => $q->where('company', $company))->orderBy('lft')->get();
    }
}

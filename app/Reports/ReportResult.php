<?php

namespace App\Reports;

/**
 * What a report returns: columns, rows and an optional totals row. Amounts
 * stay exact strings (3 decimals); the page formats them with the currency's
 * decimals and CSV keeps them exact.
 */
final class ReportResult
{
    /**
     * @param  list<array{key: string, label: string, type?: string}>  $columns  type: text (default), date, currency
     * @param  list<array<string, mixed>>  $rows  values by column key, plus optional _indent (int), _bold (bool), _url (string, for the first text column)
     * @param  array<string, mixed>|null  $totals
     * @param  list<string>  $notes  shown above the table, e.g. a row limit
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly ?array $totals = null,
        public readonly int $decimals = 0,
        public readonly ?string $currency = null,
        public readonly array $notes = [],
        public readonly ?string $subtitle = null,
    ) {}
}

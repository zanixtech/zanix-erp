<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Builds resources/charts/iraqi_unified.json from the official Iraqi Unified
 * Accounting System chart (IFRS edition 2026, docs/reference/iuas), keeping
 * codes and Arabic names exactly as given. Only root and account types are
 * added, from the chart's structure:
 *   1 الأصول → Asset · 2 الالتزامات وحقوق الملكية → Liability (26 حقوق الملكية → Equity)
 *   3 الاستخدامات → Expense · 4 الموارد → Income
 */
#[Signature('zanix:charts:build-iraqi {source=docs/reference/iuas/iraqi_unified_coa_ifrs_2026.json}')]
#[Description('Rebuild the Iraqi unified chart template from the official source file')]
class BuildIraqiChart extends Command
{
    /** Account types by code prefix, longest prefix first; only postable accounts get one. */
    private const TYPES = [
        '1341' => 'Cash', '1343' => 'Cash', '1342' => 'Bank',
        '1321' => 'Receivable', '1322' => 'Receivable',
        '2321' => 'Payable', '2322' => 'Payable',
        '131' => 'Stock', '111' => 'Fixed Asset',
        '221' => 'Accumulated Depreciation', '222' => 'Accumulated Depreciation', '223' => 'Accumulated Depreciation',
        '226' => 'Accumulated Depreciation', '227' => 'Accumulated Depreciation', '228' => 'Accumulated Depreciation', '229' => 'Accumulated Depreciation',
        '26' => 'Equity', '36' => 'Cost of Goods Sold', '37' => 'Depreciation',
        '3' => 'Expense Account', '4' => 'Income Account',
    ];

    public function handle(): int
    {
        $rows = json_decode((string) file_get_contents(base_path($this->argument('source'))), true);
        if (! is_array($rows)) {
            $this->components->error('The source file is not valid JSON.');

            return self::FAILURE;
        }

        $byCode = collect($rows)->keyBy('code');
        $accounts = [];

        foreach ($rows as $row) {
            $root = $row['code'][0];
            $accounts[] = array_filter([
                'number' => $row['code'],
                'name' => trim($row['name_ar']),
                'parent' => $row['parent_code'],
                'group' => ! $row['is_postable'],
                'root_type' => match (true) {
                    $root === '1' => 'Asset',
                    $root === '2' && str_starts_with($row['code'], '26') => 'Equity',
                    $root === '2' => 'Liability',
                    $root === '3' => 'Expense',
                    default => 'Income',
                },
                'type' => $row['is_postable'] ? $this->type($row['code'], $row['name_ar']) : null,
                'legacy_2011' => $row['legacy_code_2011'] ?? null,
            ], fn ($v) => $v !== null && $v !== false);

            if ($row['parent_code'] && ! $byCode->has($row['parent_code'])) {
                $this->components->error("Account {$row['code']} has an unknown parent {$row['parent_code']}.");

                return self::FAILURE;
            }
        }

        $template = [
            'name' => 'النظام المحاسبي الموحد (IFRS 2026)',
            'description' => 'Iraqi Unified Accounting System, IFRS edition 2026. Codes and Arabic names as published.',
            'format' => 'flat',
            // A profit goes to 2631 الفائض المتراكم and a loss to 2632 العجز المتراكم; partners'
            // capital goes under 2611 رأس المال المدفوع. The chart has no group for partners'
            // withdrawals, so Zanix adds one under 26 حقوق الملكية when the first partner is created.
            // Stock: 13171 مخزون البضائع بغرض البيع, differences to 1326812 فروقات مخزنية لظروف عادية,
            // cost of sales to 3641 كلف البضائع المباعة.
            'roles' => ['retained_earnings' => '2631', 'accumulated_deficit' => '2632', 'partner_capital_group' => '2611', 'equity_root' => '26',
                // Count shortages to 1326812 (debit differences), surpluses to 232682 (credit differences).
                'inventory' => '13171', 'stock_adjustment' => '1326812', 'stock_surplus' => '232682', 'cogs' => '3641',
                // Customers and suppliers: private-sector debtors and creditors; sales of goods for resale.
                'receivable' => '13214', 'payable' => '23214', 'income' => '4211',
                // Exchange differences: gains 4355, losses 3355; cash in hand 1343.
                'exchange_gain' => '4355', 'exchange_loss' => '3355', 'cash' => '1343',
                // Goods received before the supplier's invoice: an accrued liability, 23263 مصاريف مستحقة.
                'stock_received_not_billed' => '23263',
                // Cheques waiting to clear: received ones under collection (13441), issued ones as private-sector notes payable.
                'cheques_received' => '13441', 'cheques_issued' => '23224'],
            'accounts' => $accounts,
        ];

        file_put_contents(resource_path('charts/iraqi_unified.json'), json_encode($template, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n");
        $this->components->info(count($accounts).' accounts written to resources/charts/iraqi_unified.json');

        return self::SUCCESS;
    }

    private function type(string $code, string $name): ?string
    {
        if (str_contains($name, 'ضريب')) {
            return 'Tax';
        }

        foreach (self::TYPES as $prefix => $type) {
            if (str_starts_with($code, (string) $prefix)) {
                return $type;
            }
        }

        return null;
    }
}

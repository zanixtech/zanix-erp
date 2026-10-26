<?php

namespace App\Reports\Accounting;

use App\Accounting\ExchangeRates;
use App\Accounting\Statements\StatementEngine;
use App\Models\User;
use App\Printing\Money;
use App\Reports\ReportResult;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Carbon;

/**
 * The official statements of the Iraqi unified accounting system (spec §6.1:
 * in the Iraqi format, printable in Arabic, convertible to IQD), from the
 * line-by-line mapping in resources/statements/iraqi_unified.json. Check
 * lines that aren't zero are shown at the top.
 */
class IraqiStatementsReport extends AccountingReport
{
    public const STATEMENTS = [
        'BS' => 'قائمة المركز المالي',
        'IS_FUNCTION' => 'قائمة الدخل الشامل (حسب الوظيفة)',
        'IS_NATURE' => 'قائمة الدخل الشامل (حسب الطبيعة)',
        'IS_CONDENSED' => 'قائمة الدخل الشامل (مختصرة)',
        'CF_DIRECT' => 'قائمة التدفقات النقدية (الطريقة المباشرة)',
        'CF_INDIRECT' => 'قائمة التدفقات النقدية (الطريقة غير المباشرة)',
        'SOCE' => 'قائمة التغيرات في حقوق الملكية',
    ];

    public static function key(): string
    {
        return 'iraqi-statements';
    }

    public function label(): string
    {
        return __('Iraqi Official Statements');
    }

    public function description(): string
    {
        return __('The model financial statements of the Iraqi unified accounting system, for companies on the Iraqi chart.');
    }

    public function orientation(): string
    {
        return 'P';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            Select::make('statement')->label(__('Statement'))->options(self::STATEMENTS)->required()->live()->selectablePlaceholder(false),
            ...$this->dateFields(),
            ...array_slice($this->presentationFields(), 1), // no detail level: the layout is fixed
            Toggle::make('compare')->label(__('Compare with the previous period'))->live(),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);

        return $base + ['statement' => 'BS', 'compare' => false] + $this->presentationDefaults($base['company_id']);
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $statement = array_key_exists($filters['statement'] ?? '', self::STATEMENTS) ? $filters['statement'] : 'BS';
        $engine = new StatementEngine;
        $notes = $company->chart_template === 'iraqi_unified' ? [] : [__('This company doesn\'t use the Iraqi chart of accounts, so most lines will be empty.')];

        if ($statement === 'SOCE') {
            return $this->equity($engine, $company, $from, $to, $filters, $notes);
        }

        // Columns: the period, and optionally the one before (balance sheet: the previous period end).
        $periods = ['amount' => [$from, $to]];
        if (! empty($filters['compare'])) {
            $periods['previous'] = $statement === 'BS'
                ? [Carbon::parse($from)->subYear()->toDateString(), Carbon::parse($from)->subDay()->toDateString()]
                : [Carbon::parse($from)->subYear()->toDateString(), Carbon::parse($to)->subYear()->toDateString()];
        }

        $values = $rates = [];
        $presentation = null;
        foreach ($periods as $key => [$start, $end]) {
            $values[$key] = $engine->compute($company, $statement, $start, $end);
            $presentation = $this->presentation($company, $filters, $end);
            $rates[$key] = $presentation['rate'];
            $presentation['note'] && $notes[] = $presentation['note'];
        }

        $rows = [];
        foreach ($engine->statements()[$statement] as $line) {
            if ($line['type'] === 'check') {
                foreach ($periods as $key => [$start, $end]) {
                    if (bccomp((string) $values[$key][$line['line_id']], '0', 3) !== 0) {
                        $notes[] = __('Check not zero (:date): :check = :amount. :hint', ['date' => $end, 'check' => $line['label_ar'],
                            'amount' => Money::format((string) $values[$key][$line['line_id']], self::decimals($company)), 'hint' => $line['note']]);
                    }
                }

                continue;
            }
            if (in_array($line['type'], ['note', 'input'], true)) {
                continue;
            }
            $row = ['code' => self::code($line), 'account' => $line['label_ar'],
                '_bold' => in_array($line['type'], ['header', 'subtotal', 'total'], true),
                '_indent' => in_array($line['type'], ['line', 'contra', 'memo'], true) ? 1 : 0];
            if ($line['type'] !== 'header') {
                foreach ($periods as $key => $p) {
                    $row[$key] = ExchangeRates::convert((string) $values[$key][$line['line_id']], $rates[$key]);
                }
            }
            $rows[] = $row;
        }

        $label = fn (array $p) => $statement === 'BS' ? $p[1] : $p[0].' – '.$p[1];

        return new ReportResult(
            columns: [
                ['key' => 'code', 'label' => __('Code')],
                ['key' => 'account', 'label' => self::STATEMENTS[$statement]],
                ['key' => 'amount', 'label' => $label($periods['amount']), 'type' => 'currency'],
                ...(isset($periods['previous']) ? [['key' => 'previous', 'label' => $label($periods['previous']), 'type' => 'currency']] : []),
            ],
            rows: $rows,
            decimals: $presentation['decimals'],
            currency: $presentation['currency']?->code,
            notes: array_values(array_unique($notes)),
            subtitle: $company->name.' · '.($statement === 'BS' ? __('As of :date', ['date' => $to]) : $from.' – '.$to),
        );
    }

    private function equity(StatementEngine $engine, $company, string $from, string $to, array $filters, array $notes): ReportResult
    {
        $matrix = $engine->equity($company, $from, $to);
        $presentation = $this->presentation($company, $filters, $to);
        $presentation['note'] && $notes[] = $presentation['note'];
        $columns = $engine->equityColumns();
        $lines = collect($engine->statements()['SOCE'])->keyBy('line_id');

        $rows = [];
        $total = array_fill_keys(array_column($columns, 'id'), '0');
        foreach ($matrix as $id => $cells) {
            $line = $lines[$id];
            $top = in_array($id, ['R261', 'R2615', 'R262', 'R263', 'R2633', 'R264'], true);
            $row = ['code' => self::code($line), 'account' => $line['label_ar'], '_bold' => $top, '_indent' => $top ? 0 : 1];
            foreach ($columns as $column) {
                $row[$column['id']] = ExchangeRates::convert($cells[$column['id']], $presentation['rate']);
                if ($top) {
                    $total[$column['id']] = bcadd($total[$column['id']], $row[$column['id']], 3);
                }
            }
            $movements = array_reduce(array_slice(array_column($columns, 'id'), 1, -1), fn (string $s, string $c) => bcadd($s, $cells[$c], 3), $cells['OPEN']);
            if (bccomp(bcadd($movements, $cells['UNCLASSIFIED'], 3), $cells['CLOSE'], 3) !== 0 || bccomp($cells['UNCLASSIFIED'], '0', 3) !== 0) {
                $notes[] = __(':row: movements of :amount match no column rule. Check the entries on these accounts.', ['row' => $line['label_ar'], 'amount' => Money::format($cells['UNCLASSIFIED'], self::decimals($company))]);
            }
            $rows[] = $row;
        }

        return new ReportResult(
            columns: [
                ['key' => 'code', 'label' => __('Code')],
                ['key' => 'account', 'label' => self::STATEMENTS['SOCE']],
                ...array_map(fn ($c) => ['key' => $c['id'], 'label' => $c['label_ar'], 'type' => 'currency'], $columns),
            ],
            rows: $rows,
            totals: ['account' => $lines['TOTAL']['label_ar']] + $total,
            decimals: $presentation['decimals'],
            currency: $presentation['currency']?->code,
            notes: array_values(array_unique($notes)),
            subtitle: $company->name.' · '.$from.' – '.$to,
        );
    }

    /** The model's code, or, where the mapping corrected it (CODE FIXED, NARROWED, WIDENED), the codes actually used. */
    private static function code(array $line): string
    {
        return str_starts_with((string) $line['flag'], 'CODE') && $line['include']
            ? implode('، ', $line['include']).($line['exclude'] ? ' عدا '.implode('، ', $line['exclude']) : '')
            : (string) $line['template_code'];
    }

    public function export(array $filters, User $user): ReportResult
    {
        return $this->run($filters, $user);
    }
}

<?php

namespace App\Accounting\Statements;

use App\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Official financial statements from a mapping file (spec §6.1: Iraqi unified
 * accounting system format). resources/statements/{name}.json defines each
 * statement line by line: the account code prefixes it sums (include /
 * exclude), how (closing or opening balance, movement in the period, change,
 * cash in or out by offsetting account) and on which side (Dr or Cr), and
 * formulas over other lines. The mapping is data, so the accountant's
 * corrections change the file, not the code.
 *
 * Only postable accounts are summed, so a group and its children are never
 * counted twice. Period movements leave out the year-closing entry, so a
 * closed year still shows its results; balances include it.
 */
class StatementEngine
{
    private array $mapping;

    public function __construct(string $name = 'iraqi_unified')
    {
        $path = resource_path("statements/{$name}.json");
        if (! is_file($path)) {
            throw new RuntimeException("Statement mapping {$name} does not exist.");
        }
        $this->mapping = json_decode(file_get_contents($path), true);
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function statements(): array
    {
        return $this->mapping['statements'];
    }

    /** @return list<array{id: string, label_ar: string, rule: string}> */
    public function equityColumns(): array
    {
        return $this->mapping['soce_columns'];
    }

    /**
     * Every line's value for a period (balances at $to, opening at $from).
     *
     * @return array<string, ?string> line_id => amount (3 decimals); null for input lines
     */
    public function compute(Company $company, string $statement, string $from, string $to): array
    {
        $lines = $this->mapping['statements'][$statement] ?? throw new RuntimeException("Unknown statement {$statement}.");
        $data = $this->ledger($company, $from, $to);

        $values = [];
        foreach ($lines as $line) {
            $values[$line['line_id']] = match ($line['measure']) {
                'closing' => $this->sum($data['closing'], $line),
                'opening' => $this->sum($data['opening'], $line),
                'period' => $this->sum($data['period'], $line),
                'change' => bcsub($this->sum($data['closing'], $line), $this->sum($data['opening'], $line), 3),
                'cash_in', 'cash_out', 'cash_fx' => $this->cash($data['cash'], $line, $lines),
                'cash_unclassified' => $this->unclassified($data['cash'], $lines),
                default => null,
            };
        }

        $engine = [
            'PL_ALL' => $this->sum($data['period'], ['include' => ['3', '4'], 'exclude' => [], 'basis' => 'Cr']),
            'CASH_ACT' => $this->sum($data['closing'], ['include' => $this->mapping['conventions']['cash_accounts'], 'exclude' => [], 'basis' => 'Dr']),
        ];
        $formulas = collect($lines)->where('measure', 'formula')->keyBy('line_id');
        $resolve = function (string $id, int $depth = 0) use (&$resolve, &$values, $formulas, $engine): string {
            if (isset($engine[$id])) {
                return $engine[$id];
            }
            if (! $formulas->has($id) || $depth > 50) {
                return $values[$id] ?? '0';
            }
            if (isset($values[$id])) {
                return $values[$id];
            }
            $total = '0';
            preg_match_all('/([+-]?)\s*([A-Za-z_][A-Za-z0-9_]*)/', $formulas[$id]['formula'], $terms, PREG_SET_ORDER);
            foreach ($terms as [, $sign, $term]) {
                $total = $sign === '-' ? bcsub($total, $resolve($term, $depth + 1), 3) : bcadd($total, $resolve($term, $depth + 1), 3);
            }

            return $values[$id] = $total;
        };
        foreach ($formulas as $id => $line) {
            $values[$id] = null;
        }
        foreach ($formulas as $id => $line) {
            $values[$id] = $resolve($id);
        }

        return $values;
    }

    /**
     * Statement of changes in equity: each row's opening balance, movements by
     * kind (the columns' rules) and closing balance. Movements no rule claims
     * are returned as "unclassified" so the check can show them.
     *
     * @return array<string, array<string, string>> row line_id => column id => amount
     */
    public function equity(Company $company, string $from, string $to): array
    {
        $data = $this->ledger($company, $from, $to);
        $rows = collect($this->mapping['statements']['SOCE'])->where('type', 'row');
        $numbers = DB::table('accounts')->where('company_id', $company->id)->pluck('account_number', 'id');

        // Each voucher's movement per account in the period, with the accounts it touched.
        $entries = DB::table('gl_entries')->where(['company_id' => $company->id, 'is_cancelled' => false])->whereBetween('posting_date', [$from, $to])
            ->get(['voucher_type', 'voucher_id', 'account_id', 'debit', 'credit']);
        $vouchers = $entries->groupBy(fn ($e) => $e->voucher_type.'#'.$e->voucher_id);

        $result = [];
        foreach ($rows as $row) {
            $cells = array_fill_keys(array_column($this->mapping['soce_columns'], 'id'), '0.000');
            $cells['OPEN'] = $this->sum($data['opening'], $row);
            $cells['CLOSE'] = $this->sum($data['closing'], $row);
            $cells['UNCLASSIFIED'] = '0.000';

            foreach ($vouchers as $lines) {
                $touched = $lines->map(fn ($e) => (string) ($numbers[$e->account_id] ?? ''))->all();
                $mine = '0';
                foreach ($lines as $e) {
                    if ($this->matches((string) ($numbers[$e->account_id] ?? ''), $row['include'], $row['exclude'])) {
                        $mine = bcadd($mine, bcsub((string) $e->credit, (string) $e->debit, 3), 3);
                    }
                }
                if (bccomp($mine, '0', 3) === 0) {
                    continue;
                }
                $column = $this->equityColumn($row, $lines->first()->voucher_type, $touched);
                $cells[$column] = bcadd($cells[$column], $mine, 3);
            }
            $result[$row['line_id']] = $cells;
        }

        return $result;
    }

    /** Which column a voucher's movement on an equity row belongs to (the SOCE sheet's rules, in priority order). */
    private function equityColumn(array $row, string $voucherType, array $touched): string
    {
        $any = fn (array $prefixes) => collect($touched)->contains(fn ($n) => $this->startsWith($n, $prefixes));
        $rowIs = fn (array $prefixes) => collect($row['include'])->contains(fn ($p) => $this->startsWith($p, $prefixes));

        return match (true) {
            $voucherType === 'year_closing' => 'PROFIT',
            $any(['2633']) => 'POLICY',
            $any(['2632']) && $any(['261', '262']) => 'WRITEOFF',
            $any(['2328']) => 'DIV',
            $any(['263']) && $any(['262']) => 'RES',
            $rowIs(['264']) => 'OCI',
            $rowIs(['2615']) => 'NCI',
            $rowIs(['261', '2621']) => 'CAP',
            default => 'UNCLASSIFIED',
        };
    }

    /** @return array{closing: array<string, string>, opening: array<string, string>, period: array<string, string>, cash: list<array{0: string, 1: string}>} */
    private function ledger(Company $company, string $from, string $to): array
    {
        $before = Carbon::parse($from)->subDay()->toDateString();
        $numbers = DB::table('accounts')->where(['company_id' => $company->id, 'is_group' => false])->pluck('account_number', 'id');
        $sums = fn ($query) => $query->groupBy('account_id')->selectRaw('account_id, sum(debit) - sum(credit) as b')->pluck('b', 'account_id')
            ->mapWithKeys(fn ($b, $id) => isset($numbers[$id]) ? [(string) $numbers[$id] => bcadd((string) $b, '0', 3)] : [])->all();
        $base = fn () => DB::table('gl_entries')->where(['company_id' => $company->id, 'is_cancelled' => false]);

        return [
            'closing' => $sums($base()->where('posting_date', '<=', $to)),
            'opening' => $sums($base()->where('posting_date', '<=', $before)),
            'period' => $sums($base()->whereBetween('posting_date', [$from, $to])->where('voucher_type', '<>', 'year_closing')),
            'cash' => $this->cashFlows($company, $from, $to, $numbers->all()),
        ];
    }

    /**
     * Cash movements by offsetting account: each voucher that touches cash
     * (134) has its net cash movement shared among its other accounts in
     * proportion to their amounts on the opposite side.
     *
     * @return list<array{0: string, 1: string}> [offsetting account number, signed amount: + cash in]
     */
    private function cashFlows(Company $company, string $from, string $to, array $numbers): array
    {
        $cashPrefixes = $this->mapping['conventions']['cash_accounts'];
        $isCash = fn (int $id) => isset($numbers[$id]) && $this->startsWith((string) $numbers[$id], $cashPrefixes);
        $flows = [];

        $entries = DB::table('gl_entries')->where(['company_id' => $company->id, 'is_cancelled' => false])->whereBetween('posting_date', [$from, $to])
            ->orderBy('id')->get(['voucher_type', 'voucher_id', 'account_id', 'debit', 'credit']);
        foreach ($entries->groupBy(fn ($e) => $e->voucher_type.'#'.$e->voucher_id) as $lines) {
            $cash = '0';
            foreach ($lines as $e) {
                if ($isCash((int) $e->account_id)) {
                    $cash = bcadd($cash, bcsub((string) $e->debit, (string) $e->credit, 3), 3);
                }
            }
            if (bccomp($cash, '0', 3) === 0) {
                continue; // no cash, or only moved between cash accounts
            }
            $inflow = bccomp($cash, '0', 3) > 0;
            // Cash in is matched by credits elsewhere, cash out by debits.
            $others = $lines->reject(fn ($e) => $isCash((int) $e->account_id))
                ->map(fn ($e) => [(string) ($numbers[$e->account_id] ?? ''), $inflow ? bcsub((string) $e->credit, (string) $e->debit, 3) : bcsub((string) $e->debit, (string) $e->credit, 3)])
                ->filter(fn ($o) => bccomp($o[1], '0', 3) > 0)->values();
            $base = $others->reduce(fn (string $s, $o) => bcadd($s, $o[1], 3), '0');
            if (bccomp($base, '0', 3) === 0) {
                continue;
            }
            $left = ltrim($cash, '-');
            foreach ($others as $i => [$number, $amount]) {
                $share = $i === $others->count() - 1 ? $left : bcadd(bcdiv(bcmul(ltrim($cash, '-'), $amount, 9), $base, 9), '0.0005', 3);
                $left = bcsub($left, $share, 3);
                $flows[] = [$number, $inflow ? $share : bcmul($share, '-1', 3)];
            }
        }

        return $flows;
    }

    private function cash(array $flows, array $line, array $lines): string
    {
        $total = '0.000';
        foreach ($flows as [$number, $amount]) {
            if (! $this->matches($number, $line['include'], $line['exclude'])) {
                continue;
            }
            $total = match ($line['measure']) {
                'cash_in' => bccomp($amount, '0', 3) > 0 ? bcadd($total, $amount, 3) : $total,
                'cash_out' => bccomp($amount, '0', 3) < 0 ? bcsub($total, $amount, 3) : $total,
                default => bcadd($total, $amount, 3), // cash_fx: net, Dr basis
            };
        }

        return $total;
    }

    /** Cash moved against accounts that no line of the statement lists (the mapping's check: must be 0). */
    private function unclassified(array $flows, array $lines): string
    {
        $listed = array_filter($lines, fn ($l) => ! empty($l['include']));
        $total = '0.000';
        foreach ($flows as [$number, $amount]) {
            if (! collect($listed)->contains(fn ($l) => $this->matches($number, $l['include'], $l['exclude']))) {
                $total = bcadd($total, ltrim($amount, '-'), 3);
            }
        }

        return $total;
    }

    /** @param  array<string, string>  $balances  account number => debit minus credit */
    private function sum(array $balances, array $line): string
    {
        $total = '0.000';
        foreach ($balances as $number => $balance) {
            if ($this->matches((string) $number, $line['include'], $line['exclude'])) {
                $total = bcadd($total, $balance, 3);
            }
        }

        return ($line['basis'] ?? 'Dr') === 'Cr' ? bcmul($total, '-1', 3) : $total;
    }

    private function matches(string $number, array $include, array $exclude): bool
    {
        return $number !== '' && $this->startsWith($number, $include) && ! $this->startsWith($number, $exclude);
    }

    private function startsWith(string $number, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($number, (string) $prefix)) {
                return true;
            }
        }

        return false;
    }
}

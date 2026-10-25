<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Installs a chart of accounts template for a company (spec §5.1, §6.1). */
class ChartOfAccounts
{
    /** The Iraqi unified chart is the default (spec §6.1); config zanix.default_chart can change it. */
    public static function defaultTemplate(): string
    {
        return config('zanix.default_chart', 'iraqi_unified');
    }

    /** @return array<string, string> template key => name */
    public static function templates(): array
    {
        return collect(glob(resource_path('charts/*.json')))
            ->mapWithKeys(fn (string $path) => [basename($path, '.json') => json_decode(file_get_contents($path), true)['name'] ?? basename($path, '.json')])
            ->all();
    }

    public function install(Company $company, ?string $template = null): int
    {
        $template ??= self::defaultTemplate();

        if (Account::query()->where('company_id', $company->id)->exists()) {
            throw new RuntimeException("Company {$company->name} already has a chart of accounts.");
        }

        $path = resource_path("charts/{$template}.json");
        if (! is_file($path)) {
            throw new RuntimeException("Chart template \"{$template}\" does not exist.");
        }

        $data = json_decode(file_get_contents($path), true);
        $count = 0;
        DB::transaction(function () use ($company, $data, $template, &$count) {
            if (($data['format'] ?? 'tree') === 'flat') {
                $count = $this->installFlat($company, $data['accounts']);
            } else {
                foreach ($data['accounts'] as $root) {
                    $count += $this->create($company, $root, null, $root['root_type']);
                }
            }

            $company->forceFill(['chart_template' => $template])->save();
            foreach (['retained_earnings_account_id' => 'retained_earnings', 'default_inventory_account_id' => 'inventory',
                'stock_adjustment_account_id' => 'stock_adjustment', 'stock_surplus_account_id' => 'stock_surplus', 'default_cogs_account_id' => 'cogs', 'opening_stock_account_id' => 'opening_balance',
                'default_receivable_account_id' => 'receivable', 'default_payable_account_id' => 'payable', 'default_income_account_id' => 'income',
                'exchange_gain_account_id' => 'exchange_gain', 'exchange_loss_account_id' => 'exchange_loss',
                'stock_received_not_billed_account_id' => 'stock_received_not_billed',
                'cheques_received_account_id' => 'cheques_received', 'cheques_issued_account_id' => 'cheques_issued'] as $column => $role) {
                if (! $company->{$column} && ($account = self::role($company, $role))) {
                    $company->forceFill([$column => $account->id])->save();
                }
            }
        });

        return $count;
    }

    /**
     * The account a template names for a role (retained_earnings,
     * partner_capital_group, partner_withdrawals_group), if the company
     * still has it.
     */
    public static function role(Company $company, string $role): ?Account
    {
        $path = resource_path("charts/{$company->chart_template}.json");
        $number = $company->chart_template && is_file($path) ? (json_decode(file_get_contents($path), true)['roles'][$role] ?? null) : null;

        return $number ? Account::query()->where(['company_id' => $company->id, 'account_number' => $number])->first() : null;
    }

    /**
     * The group partners' capital or withdrawal accounts go in. A chart without
     * a withdrawals group (the Iraqi one) gets one under its equity root, so
     * the published accounts are extended, never changed. With $create false
     * it only says whether there is (or can be) one.
     */
    public static function partnerGroup(Company $company, string $role, bool $create = true): Account|bool|null
    {
        if ($group = self::role($company, $role)) {
            return $create ? $group : true;
        }
        if ($role !== 'partner_withdrawals_group' || ! ($parent = self::role($company, 'equity_root'))) {
            return $create ? null : false;
        }
        if (! $create) {
            return true;
        }

        $name = __('Partners\' Withdrawals');

        return Account::query()->where(['company_id' => $company->id, 'parent_account_id' => $parent->id, 'account_name' => $name])->first()
            ?? Account::query()->create([
                'company_id' => $company->id, 'account_number' => self::nextNumber($company, $parent), 'account_name' => $name,
                'parent_account_id' => $parent->id, 'root_type' => $parent->root_type, 'is_group' => true, 'is_enabled' => true,
            ]);
    }

    /**
     * The next free number under a group, inside its code range: after its
     * last child, else the first gap (26 with 261…264, 269 → 265), else one
     * level down for an empty group (3100 → 3110, 2611 → 26111).
     */
    public static function nextNumber(Company $company, Account $group): ?string
    {
        $number = (string) $group->account_number;
        if (! ctype_digit($number)) {
            return null;
        }

        $stem = rtrim($number, '0') ?: $number;
        $taken = Account::query()->where('company_id', $company->id)->pluck('account_number')->filter()->flip();
        $children = Account::query()->where(['company_id' => $company->id, 'parent_account_id' => $group->id])->pluck('account_number')
            ->filter(fn ($n) => ctype_digit((string) $n) && str_starts_with($n, $stem))->sortBy(fn ($n) => [strlen($n), $n]);

        $length = $children->isNotEmpty() ? strlen($children->last()) : (strlen($stem) < strlen($number) ? strlen($number) : strlen($number) + 1);
        $first = str_pad($stem.'1', $length, '0');
        $fits = fn (string $n) => strlen($n) === $length && str_starts_with($n, $stem);

        foreach (array_filter([$children->isNotEmpty() ? bcadd($children->last(), '1') : null, $first]) as $start) {
            for ($n = $start; $fits($n); $n = bcadd($n, '1')) {
                if (! $taken->has($n)) {
                    return $n;
                }
            }
        }

        return null;
    }

    /**
     * A flat list with parent codes (e.g. the Iraqi chart's 1,176 accounts):
     * inserted in bulk, then parents linked by code.
     *
     * @param  list<array{number: string, name: string, parent?: ?string, group?: bool, root_type: string, type?: ?string}>  $rows
     */
    private function installFlat(Company $company, array $rows): int
    {
        $now = now();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('accounts')->insert(array_map(fn (array $r) => [
                'company_id' => $company->id,
                'account_number' => $r['number'],
                'account_name' => $r['name'],
                'root_type' => $r['root_type'],
                'account_type' => $r['type'] ?? null,
                'is_group' => (bool) ($r['group'] ?? false),
                'is_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        $ids = DB::table('accounts')->where('company_id', $company->id)->pluck('id', 'account_number');
        $byParent = [];
        foreach ($rows as $r) {
            if (! empty($r['parent'])) {
                $byParent[$ids[$r['parent']]][] = $ids[$r['number']];
            }
        }
        foreach ($byParent as $parentId => $children) {
            DB::table('accounts')->whereIn('id', $children)->update(['parent_account_id' => $parentId]);
        }

        return count($rows);
    }

    private function create(Company $company, array $node, ?int $parentId, string $rootType): int
    {
        $isGroup = (bool) ($node['group'] ?? false);
        $account = Account::query()->create([
            'company_id' => $company->id,
            'account_number' => $node['number'] ?? null,
            'account_name' => $node['name'],
            'parent_account_id' => $parentId,
            'root_type' => $rootType,
            'account_type' => $node['type'] ?? null,
            'is_group' => $isGroup,
            'is_enabled' => true,
        ]);

        $count = 1;
        foreach ($node['children'] ?? [] as $child) {
            $count += $this->create($company, $child, $account->id, $rootType);
        }

        return $count;
    }
}

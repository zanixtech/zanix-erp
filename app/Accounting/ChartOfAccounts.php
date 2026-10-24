<?php

namespace App\Accounting;

use App\Models\Account;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Installs a chart of accounts template for a company (spec §5.1, §6.1). */
class ChartOfAccounts
{
    public const DEFAULT_TEMPLATE = 'standard';

    /** @return array<string, string> template key => name */
    public static function templates(): array
    {
        return collect(glob(resource_path('charts/*.json')))
            ->mapWithKeys(fn (string $path) => [basename($path, '.json') => json_decode(file_get_contents($path), true)['name'] ?? basename($path, '.json')])
            ->all();
    }

    public function install(Company $company, string $template = self::DEFAULT_TEMPLATE): int
    {
        if (Account::query()->where('company_id', $company->id)->exists()) {
            throw new RuntimeException("Company {$company->name} already has a chart of accounts.");
        }

        $path = resource_path("charts/{$template}.json");
        if (! is_file($path)) {
            throw new RuntimeException("Chart template \"{$template}\" does not exist.");
        }

        $count = 0;
        DB::transaction(function () use ($company, $path, &$count) {
            foreach (json_decode(file_get_contents($path), true)['accounts'] as $root) {
                $count += $this->create($company, $root, null, $root['root_type']);
            }
        });

        return $count;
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

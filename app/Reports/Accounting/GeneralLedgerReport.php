<?php

namespace App\Reports\Accounting;

use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Models\CostCenter;
use App\Models\DocType;
use App\Models\GlEntry;
use App\Models\User;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every ledger line in a period (spec §6.1), with the opening balance, the
 * running balance and the closing balance. Cancelled documents are left out:
 * their lines and the mirror lines that reversed them cancel each other.
 */
class GeneralLedgerReport extends AccountingReport
{
    /** Rows shown on screen; exports include every row. */
    public const SCREEN_LIMIT = 1000;

    public static function key(): string
    {
        return 'general-ledger';
    }

    public function label(): string
    {
        return __('General Ledger');
    }

    /** With the accounts, as in ERPNext's Accounting workspace. */
    public function module(): string
    {
        return 'accounting';
    }

    public function description(): string
    {
        return __('Every entry posted to the accounts in a period, with opening, running and closing balances.');
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            ...$this->dateFields(),
            Input::select('account_id', __('Account'), fn (array $v) => $this->accountOptions($v['company_id'] ? (int) $v['company_id'] : null))->searchable()
                ->help(__('A group includes every account inside it.')),
            Input::select('cost_center_id', __('Cost Center'), fn (array $v) => CostCenter::query()->where('company_id', $v['company_id'])->orderBy('cost_center_name')->pluck('cost_center_name', 'id')->all())
                ->searchable(),
            Input::select('party_type', __('Party Type'), self::partyTypes())
                ->onChange(fn () => ['customer_id' => null, 'supplier_id' => null]),
            Input::link('customer_id', __('Party'), 'customer')->visibleWhen(fn (array $v) => ($v['party_type'] ?? null) === 'customer'),
            Input::link('supplier_id', __('Party'), 'supplier')->visibleWhen(fn (array $v) => ($v['party_type'] ?? null) === 'supplier'),
            Input::text('voucher_no', __('Document Number')),
        ];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['account_id' => null, 'cost_center_id' => null, 'party_type' => null, 'customer_id' => null, 'supplier_id' => null, 'voucher_no' => null];
    }

    public function run(array $filters, User $user, ?int $limit = self::SCREEN_LIMIT): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $accounts = $this->accounts($company)->keyBy('id');
        $accountIds = filled($filters['account_id'] ?? null) ? $this->withDescendants($accounts, (int) $filters['account_id']) : null;
        // Party type alone: every customer (or supplier); with a party: that one.
        $partyType = array_key_exists($filters['party_type'] ?? '', self::partyTypes()) ? $filters['party_type'] : null;
        $partyId = $partyType && filled($filters[$partyType.'_id'] ?? null) ? (int) $filters[$partyType.'_id'] : null;

        $scope = fn (Builder $q) => $q->where(['company_id' => $company->id, 'is_cancelled' => false])
            ->when($accountIds !== null, fn ($q) => $q->whereIn('account_id', $accountIds))
            ->when(filled($filters['cost_center_id'] ?? null), fn ($q) => $q->where('cost_center_id', $filters['cost_center_id']))
            ->when($partyType, fn ($q) => $q->where('party_type', $partyType))
            ->when($partyId, fn ($q) => $q->where('party_id', $partyId))
            ->when(filled($filters['voucher_no'] ?? null), fn ($q) => $q->where('voucher_no', 'ilike', '%'.trim($filters['voucher_no']).'%'));

        $sums = fn (Builder $q) => $q->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();
        $opening = $sums(GlEntry::query()->tap($scope)->where('posting_date', '<', $from));
        $period = $sums(GlEntry::query()->tap($scope)->whereBetween('posting_date', [$from, $to]));
        $count = GlEntry::query()->tap($scope)->whereBetween('posting_date', [$from, $to])->count();

        $openingBalance = bcsub((string) $opening->debit, (string) $opening->credit, 3);
        $costCenters = CostCenter::query()->where('company_id', $company->id)->pluck('cost_center_name', 'id');
        $docTypes = DocType::query()->get()->keyBy('name');

        $rows = [[
            'posting_date' => $from, 'account' => __('Opening balance'), '_bold' => true,
            'debit' => bccomp($openingBalance, '0', 3) > 0 ? $openingBalance : null,
            'credit' => bccomp($openingBalance, '0', 3) < 0 ? ltrim($openingBalance, '-') : null,
            'balance' => $openingBalance,
        ]];

        $balance = $openingBalance;
        $entries = GlEntry::query()->tap($scope)->whereBetween('posting_date', [$from, $to])
            ->orderBy('posting_date')->orderBy('id')->when($limit, fn ($q) => $q->limit($limit))->get();

        $parties = $this->partyNames($entries);
        foreach ($entries as $entry) {
            $balance = bcadd($balance, bcsub((string) $entry->debit, (string) $entry->credit, 3), 3);
            $account = $accounts->get($entry->account_id);
            $rows[] = [
                'posting_date' => $entry->posting_date->toDateString(),
                'account' => $account?->label(),
                'voucher' => $entry->voucher_no,
                '_url' => DocumentUrls::edit($entry->voucher_type, $entry->voucher_id),
                'voucher_type' => $docTypes->get($entry->voucher_type)?->displayLabel() ?? (string) str($entry->voucher_type)->headline(),
                'debit' => bccomp((string) $entry->debit, '0', 3) ? (string) $entry->debit : null,
                'credit' => bccomp((string) $entry->credit, '0', 3) ? (string) $entry->credit : null,
                'balance' => $balance,
                'party_type' => $entry->party_type ? self::partyTypes()[$entry->party_type] ?? null : null,
                'party' => $entry->party_type ? $parties[$entry->party_type][$entry->party_id] ?? null : null,
                'cost_center' => $costCenters->get($entry->cost_center_id),
                'remarks' => $entry->remarks,
            ];
        }

        $closing = bcadd($openingBalance, bcsub((string) $period->debit, (string) $period->credit, 3), 3);
        $truncated = $limit && $count > $limit;
        if (! $truncated) {
            $rows[] = [
                'posting_date' => $to, 'account' => __('Closing balance'), '_bold' => true,
                'debit' => bccomp($closing, '0', 3) > 0 ? $closing : null,
                'credit' => bccomp($closing, '0', 3) < 0 ? ltrim($closing, '-') : null,
                'balance' => $closing,
            ];
        }

        return new ReportResult(
            columns: [
                ['key' => 'posting_date', 'label' => __('Date'), 'type' => 'date'],
                ['key' => 'account', 'label' => __('Account')],
                ['key' => 'voucher', 'label' => __('Document')],
                ['key' => 'voucher_type', 'label' => __('Type')],
                ['key' => 'debit', 'label' => __('Debit'), 'type' => 'currency'],
                ['key' => 'credit', 'label' => __('Credit'), 'type' => 'currency'],
                ['key' => 'balance', 'label' => __('Balance'), 'type' => 'currency'],
                ['key' => 'party_type', 'label' => __('Party Type')],
                ['key' => 'party', 'label' => __('Party')],
                ['key' => 'cost_center', 'label' => __('Cost Center')],
                ['key' => 'remarks', 'label' => __('Remarks')],
            ],
            rows: $rows,
            totals: ['account' => __('Total for the period'), 'debit' => (string) bcadd((string) $period->debit, '0', 3), 'credit' => (string) bcadd((string) $period->credit, '0', 3)],
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: $truncated ? [__('Showing the first :limit of :count entries. Narrow the dates or the account, or export to see them all; the totals cover every entry.', ['limit' => number_format($limit), 'count' => number_format($count)])] : [],
            subtitle: $company->name.' · '.$from.' – '.$to.($accountIds !== null ? ' · '.$accounts->get((int) $filters['account_id'])?->label() : '')
                .($partyId ? ' · '.($this->partyNames(collect([(object) ['party_type' => $partyType, 'party_id' => $partyId]]))[$partyType][$partyId] ?? '') : ($partyType ? ' · '.self::partyTypes()[$partyType] : '')),
        );
    }

    public function export(array $filters, User $user): ReportResult
    {
        return $this->run($filters, $user, limit: null);
    }

    /** @return array<string, string> the party types a ledger line can name */
    private static function partyTypes(): array
    {
        return ['customer' => __('Customer'), 'supplier' => __('Supplier')];
    }

    /**
     * Names of the parties on these lines, by type and id.
     *
     * @param  iterable<object>  $entries
     * @return array<string, array<int, string>>
     */
    private function partyNames(iterable $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            if (isset(self::partyTypes()[$entry->party_type ?? '']) && $entry->party_id) {
                $ids[$entry->party_type][] = (int) $entry->party_id;
            }
        }

        return collect($ids)->map(fn (array $list, string $type) => DB::table($type.'s')->whereIn('id', array_unique($list))
            ->pluck($type.'_name', 'id')->all())->all();
    }

    /** @return list<int> */
    private function withDescendants($accounts, int $id): array
    {
        $children = $accounts->groupBy('parent_account_id');
        $ids = [];
        $walk = function (int $id) use (&$walk, &$ids, $children) {
            $ids[] = $id;
            foreach ($children->get($id, []) as $child) {
                $walk($child->id);
            }
        };
        $walk($id);

        return $ids;
    }
}

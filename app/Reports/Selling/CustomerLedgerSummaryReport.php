<?php

namespace App\Reports\Selling;

use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use App\Selling\Territories;
use Illuminate\Support\Facades\DB;

/**
 * Like ERPNext's Customer Ledger Summary: for each customer, what they owed
 * at the start of the period, what was invoiced, returned, paid and given as
 * a discount in it, and what they owe at its end. Read from the books, in the
 * company's currency, so it always agrees with the General Ledger.
 */
class CustomerLedgerSummaryReport extends AccountingReport
{
    public static function key(): string
    {
        return 'customer-ledger-summary';
    }

    public function label(): string
    {
        return __('Customer Ledger Summary');
    }

    public function description(): string
    {
        return __('Each customer\'s opening balance, invoiced, returned, paid, discounts and closing balance for a period.');
    }

    public function docType(): string
    {
        return 'customer';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            ...$this->dateFields(),
            Input::link('customer_id', __('Customer'), 'customer'),
            Input::link('customer_group_id', __('Customer Group'), 'customer_group')->help(__('Includes the groups inside it.')),
            Input::link('territory_id', __('Territory'), 'territory')->help(__('Customers in it, and in the zones inside it.')),
            Input::link('sales_person_id', __('Sales Person'), 'sales_person')->help(__('The customer\'s own sales person, or the one on any of their invoices.')),
        ];
    }

    public function defaults(User $user): array
    {
        $base = $this->baseDefaults($user);

        return $base + ['from_date' => now()->startOfMonth()->toDateString(), 'to_date' => now()->toDateString(),
            'customer_id' => null, 'customer_group_id' => null, 'territory_id' => null, 'sales_person_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        [$from, $to] = $this->dates($filters);
        $customers = $this->customers($filters, $company->id);

        $sums = DB::table('gl_entries')->where(['company_id' => $company->id, 'party_type' => 'customer', 'is_cancelled' => false])->where('posting_date', '<=', $to)
            ->when($customers !== null, fn ($q) => $q->whereIn('party_id', $customers))
            ->groupBy('party_id')->selectRaw('party_id,
                sum(case when posting_date < ? then debit - credit else 0 end) as opening,
                sum(case when posting_date >= ? and voucher_type = \'sales_invoice\' then debit else 0 end) as invoiced,
                sum(case when posting_date >= ? and voucher_type = \'sales_return\' then credit else 0 end) as returned,
                sum(case when posting_date >= ? then case voucher_type when \'payment_entry\' then credit - debit when \'sales_invoice\' then credit when \'sales_return\' then -debit else 0 end else 0 end) as paid,
                sum(case when posting_date >= ? and voucher_type = \'invoice_discount\' then credit - debit else 0 end) as discounts,
                sum(debit - credit) as closing', [$from, $from, $from, $from, $from])
            ->get()->keyBy('party_id');

        $info = DB::table('customers as c')->leftJoin('territories as t', 't.id', '=', 'c.territory_id')->leftJoin('customer_groups as g', 'g.id', '=', 'c.customer_group_id')
            ->whereIn('c.id', $sums->keys())->get(['c.id', 'c.name', 'c.customer_name', 't.territory_name', 'g.customer_group_name'])->keyBy('id');
        $people = $this->salesPeople($sums->keys()->all(), $company->id);

        $rows = [];
        foreach ($sums as $id => $s) {
            $row = array_map(fn ($v) => bcadd((string) $v, '0', 3), ['opening' => $s->opening, 'invoiced' => $s->invoiced, 'returned' => $s->returned, 'paid' => $s->paid, 'discounts' => $s->discounts]);
            $closing = bcadd((string) $s->closing, '0', 3);
            // Everything else that moved the balance (journal entries, exchange differences, ...), so the line always adds up.
            $row['other'] = bcsub(bcsub(bcsub(bcsub(bcadd($row['opening'], $row['invoiced'], 3), $row['returned'], 3), $row['paid'], 3), $row['discounts'], 3), $closing, 3);
            $row['closing'] = $closing;
            if (collect($row)->every(fn ($v) => bccomp($v, '0', 3) === 0)) {
                continue;
            }
            $c = $info[$id] ?? null;
            $rows[] = ['customer' => $c?->customer_name ?? '#'.$id, '_url' => DocumentUrls::edit('customer', (int) $id), 'code' => $c?->name,
                'territory' => $c?->territory_name, 'group' => $c?->customer_group_name, 'sales_person' => implode(', ', $people[$id] ?? [])] + $row;
        }
        usort($rows, fn ($a, $b) => strcasecmp((string) $a['customer'], (string) $b['customer']));
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'code', 'label' => __('Code')],
                ['key' => 'territory', 'label' => __('Territory')],
                ['key' => 'group', 'label' => __('Customer Group')],
                ['key' => 'sales_person', 'label' => __('Sales Person')],
                ['key' => 'opening', 'label' => __('Opening Balance'), 'type' => 'currency'],
                ['key' => 'invoiced', 'label' => __('Invoiced'), 'type' => 'currency'],
                ['key' => 'returned', 'label' => __('Returned'), 'type' => 'currency'],
                ['key' => 'paid', 'label' => __('Paid'), 'type' => 'currency'],
                ['key' => 'discounts', 'label' => __('Discounts'), 'type' => 'currency'],
                ['key' => 'other', 'label' => __('Other Adjustments'), 'type' => 'currency'],
                ['key' => 'closing', 'label' => __('Closing Balance'), 'type' => 'currency'],
            ],
            rows: $rows,
            totals: ['customer' => __('Total')] + collect(['opening', 'invoiced', 'returned', 'paid', 'discounts', 'other', 'closing'])->mapWithKeys(fn ($k) => [$k => $sum($k)])->all(),
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            notes: [__('From the books, in the company\'s currency. Closing = Opening + Invoiced − Returned − Paid − Discounts − Other Adjustments. A positive balance is owed to you; a negative one is the customer\'s credit or advance. Paid includes what was paid at the sale, less money refunded on returns; Other Adjustments are journal entries and anything else.')],
            subtitle: $company->name.' · '.__(':from to :to', ['from' => $from, 'to' => $to]),
        );
    }

    /** @return list<int>|null the customers the filters keep; null keeps them all */
    private function customers(array $filters, int $companyId): ?array
    {
        $byGroup = filled($filters['customer_group_id'] ?? null) ? self::tree('customer_groups', 'parent_customer_group_id', (int) $filters['customer_group_id']) : null;
        $byTerritory = filled($filters['territory_id'] ?? null) ? Territories::withZones((int) $filters['territory_id']) : null;
        $person = filled($filters['sales_person_id'] ?? null) ? (int) $filters['sales_person_id'] : null;
        if (! filled($filters['customer_id'] ?? null) && $byGroup === null && $byTerritory === null && $person === null) {
            return null;
        }

        return DB::table('customers')
            ->when(filled($filters['customer_id'] ?? null), fn ($q) => $q->where('id', (int) $filters['customer_id']))
            ->when($byGroup !== null, fn ($q) => $q->whereIn('customer_group_id', $byGroup))
            ->when($byTerritory !== null, fn ($q) => $q->whereIn('territory_id', $byTerritory))
            ->when($person !== null, fn ($q) => $q->where(fn ($q) => $q->where('sales_person_id', $person)
                ->orWhereIn('id', DB::table('sales_invoices')->where(['company_id' => $companyId, 'docstatus' => 1, 'sales_person_id' => $person])->select('customer_id'))))
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<int, list<string>> customer => their own sales person and the ones on their invoices */
    private function salesPeople(array $customers, int $companyId): array
    {
        $own = DB::table('customers')->join('sales_persons', 'sales_persons.id', '=', 'customers.sales_person_id')->whereIn('customers.id', $customers)
            ->get(['customers.id as customer_id', 'sales_persons.person_name']);
        $onInvoices = DB::table('sales_invoices')->join('sales_persons', 'sales_persons.id', '=', 'sales_invoices.sales_person_id')
            ->where(['sales_invoices.company_id' => $companyId, 'sales_invoices.docstatus' => 1])->whereIn('sales_invoices.customer_id', $customers)
            ->distinct()->get(['sales_invoices.customer_id', 'sales_persons.person_name']);

        return $own->concat($onInvoices)->groupBy('customer_id')->map(fn ($rows) => $rows->pluck('person_name')->unique()->values()->all())->all();
    }

    /** @return list<int> the record and everything under it in its tree */
    private static function tree(string $table, string $parent, int $id): array
    {
        $ids = [$id];
        for ($level = [$id], $guard = 0; $level && $guard < 50; $guard++) {
            $level = array_values(array_diff(DB::table($table)->whereIn($parent, $level)->pluck('id')->map(fn ($v) => (int) $v)->all(), $ids));
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }
}

<?php

namespace App\Reports\Selling;

use App\Forms\Input;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Printing\Money;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One customer's account statement (Hunar, 2026-12-20): the General Ledger
 * for that customer only, line by line with the opening, running and
 * closing balance. Opens for whoever may see customers, so a sales rep can
 * show a customer what they owe without seeing the rest of the books.
 */
class CustomerStatementReport extends GeneralLedgerReport
{
    /** What a statement shows of each ledger line. */
    private const COLUMNS = ['posting_date', 'voucher', 'voucher_type', 'debit', 'credit', 'balance', 'remarks'];

    public static function key(): string
    {
        return 'customer-statement';
    }

    public function label(): string
    {
        return __('Customer Statement');
    }

    public function module(): string
    {
        return 'reports';
    }

    public function description(): string
    {
        return __('One customer\'s account, line by line: what they were invoiced, paid and returned, with the balance after each.');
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
            Input::link('customer_id', __('Customer'), 'customer')->required(),
        ];
    }

    public function defaults(User $user): array
    {
        return $this->baseDefaults($user) + ['customer_id' => null];
    }

    public function run(array $filters, User $user, ?int $limit = self::SCREEN_LIMIT): ReportResult
    {
        $customer = filled($filters['customer_id'] ?? null) ? (int) $filters['customer_id'] : null;
        if (! $customer || ! app(Permissions::class)->canSee($user, DocType::named('customer'), $customer)) {
            throw ValidationException::withMessages(['customer_id' => __('Choose the customer whose statement you want to see.')]);
        }

        // Only this customer's lines: never another account, cost center or party.
        $ledger = parent::run([
            'company_id' => $filters['company_id'] ?? null, 'from_date' => $filters['from_date'] ?? null, 'to_date' => $filters['to_date'] ?? null,
            'party_type' => 'customer', 'customer_id' => $customer,
        ], $user, $limit);

        $keep = array_flip([...self::COLUMNS, '_bold', '_url']);
        $covered = $this->coveredInvoices($customer, $ledger->rows);
        $rows = array_map(function (array $row) use ($keep, $covered) {
            // The opening and closing lines name themselves in the account column.
            if (! empty($row['_bold']) && isset($row['account'])) {
                $row['voucher'] = $row['account'];
            }
            // A payment is one line at its full amount; it says which invoices it paid.
            if (empty($row['_bold']) && isset($covered[$row['voucher'] ?? ''])) {
                $row['remarks'] = trim(($row['remarks'] ?? '').' '.$covered[$row['voucher']]);
            }

            return array_intersect_key($row, $keep);
        }, $ledger->rows);

        return new ReportResult(
            columns: array_values(array_filter($ledger->columns, fn (array $c) => in_array($c['key'], self::COLUMNS, true))),
            rows: $rows,
            totals: $ledger->totals === null ? null : ['voucher' => $ledger->totals['account'] ?? null] + array_intersect_key($ledger->totals, $keep),
            decimals: $ledger->decimals,
            currency: $ledger->currency,
            notes: $ledger->notes,
            subtitle: $ledger->subtitle,
        );
    }

    /**
     * For each of the customer's payments on the statement: the invoices it paid and how much of
     * each, when it was made and later from its credit ("Invoices: ACC-SINV-1 (1,200), ...").
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string> payment number => text
     */
    private function coveredInvoices(int $customer, array $rows): array
    {
        $names = collect($rows)->filter(fn (array $r) => empty($r['_bold']) && filled($r['voucher'] ?? null))->pluck('voucher')->unique()->values();
        $payments = DB::table('payment_entries')->where('customer_id', $customer)->whereIn('name', $names)->pluck('name', 'id');
        if ($payments->isEmpty()) {
            return [];
        }
        $paid = DB::table('payment_entry_references as r')->join('sales_invoices as i', 'i.id', '=', 'r.reference_id')
            ->join('currencies as c', 'c.id', '=', 'i.currency_id')
            ->where(['r.parent_type' => 'payment_entry', 'r.parent_field' => 'references', 'r.reference_type' => 'sales_invoice'])->whereIn('r.parent_id', $payments->keys())
            ->where('r.allocated_amount', '>', 0)
            ->get(['r.parent_id as payment', 'r.idx as idx', 'i.name', 'r.allocated_amount as amount', 'c.fraction_digits'])
            ->concat(DB::table('credit_allocations as a')->join('sales_invoices as i', 'i.id', '=', 'a.parent_id')->join('currencies as c', 'c.id', '=', 'i.currency_id')
                ->where(['a.source_type' => 'payment_entry', 'a.parent_type' => 'sales_invoice'])->whereIn('a.source_id', $payments->keys())
                ->get(['a.source_id as payment', DB::raw('1000000 + a.id as idx'), 'i.name', 'a.amount', 'c.fraction_digits']));

        return $paid->sortBy(fn ($p) => [$p->payment, $p->idx])->groupBy('payment')
            ->mapWithKeys(fn ($lines, $id) => [$payments[$id] => __('Invoices: :list', ['list' => $lines->map(fn ($l) => $l->name.' ('.Money::format((string) $l->amount, (int) $l->fraction_digits).')')->join(', ')])])
            ->all();
    }
}

<?php

namespace App\Reports\Selling;

use App\Forms\Input;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Reports\Accounting\GeneralLedgerReport;
use App\Reports\ReportResult;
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
        $rows = array_map(function (array $row) use ($keep) {
            // The opening and closing lines name themselves in the account column.
            if (! empty($row['_bold']) && isset($row['account'])) {
                $row['voucher'] = $row['account'];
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
}

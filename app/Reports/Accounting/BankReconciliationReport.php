<?php

namespace App\Reports\Accounting;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\Account;
use App\Models\User;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bank reconciliation (spec §6.1): the bank account's balance in the books,
 * the entries the bank hasn't confirmed yet (not matched on a submitted
 * statement), and so the balance the bank should show.
 */
class BankReconciliationReport extends AccountingReport
{
    public static function key(): string
    {
        return 'bank-reconciliation';
    }

    public function label(): string
    {
        return __('Bank Reconciliation');
    }

    public function description(): string
    {
        return __('A bank account\'s balance in the books, what the bank hasn\'t confirmed yet, and the balance the bank should show.');
    }

    public function docType(): string
    {
        return 'bank_statement';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            Select::make('account_id')->label(__('Bank Account'))->required()->searchable()->live()
                ->options(fn (Get $get) => $this->bankAccounts($get('company_id') ? (int) $get('company_id') : null)),
            DatePicker::make('to_date')->label(__('As of'))->required()->live(onBlur: true),
        ];
    }

    public function defaults(User $user): array
    {
        $company = $this->baseDefaults($user)['company_id'];

        return ['company_id' => $company, 'account_id' => array_key_first($this->bankAccounts($company)), 'to_date' => now()->toDateString()];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $account = Account::query()->where(['company_id' => $company->id, 'is_group' => false])->find($filters['account_id'] ?? null);
        if (! $account) {
            throw ValidationException::withMessages(['account_id' => __('Choose a bank account of this company.')]);
        }
        $date = Carbon::parse($filters['to_date'] ?? now())->toDateString();

        $entries = DB::table('gl_entries')->where(['account_id' => $account->id, 'is_cancelled' => false])->where('posting_date', '<=', $date);
        $books = bcadd((string) (clone $entries)->sum(DB::raw('debit - credit')), '0', 3);
        $confirmed = DB::table('bank_statement_lines')->join('bank_statements', 'bank_statements.id', '=', 'bank_statement_lines.parent_id')
            ->where(['bank_statement_lines.parent_type' => 'bank_statement', 'bank_statements.docstatus' => 1])
            ->where('bank_statement_lines.posting_date', '<=', $date)->whereNotNull('gl_entry_id')->select('gl_entry_id');
        $open = (clone $entries)->whereNotIn('id', $confirmed)->orderBy('posting_date')->orderBy('id')
            ->get(['voucher_type', 'voucher_id', 'voucher_no', 'posting_date', 'debit', 'credit', 'remarks']);

        $notSeen = $open->reduce(fn (string $s, $e) => bcadd($s, bcsub((string) $e->debit, (string) $e->credit, 3), 3), '0');
        $bank = bcsub($books, $notSeen, 3);

        return new ReportResult(
            columns: [
                ['key' => 'posting_date', 'label' => __('Date'), 'type' => 'date'],
                ['key' => 'voucher', 'label' => __('Entry')],
                ['key' => 'remarks', 'label' => __('Remarks')],
                ['key' => 'deposit', 'label' => __('Deposit'), 'type' => 'currency'],
                ['key' => 'withdrawal', 'label' => __('Withdrawal'), 'type' => 'currency'],
            ],
            rows: [
                ['voucher' => __('Balance in the books'), 'deposit' => $books, '_bold' => true],
                ...$open->map(fn ($e) => [
                    'posting_date' => (string) $e->posting_date, 'voucher' => $e->voucher_no, 'remarks' => $e->remarks, '_indent' => 1,
                    '_url' => EditDocument::getUrl(['doctype' => $e->voucher_type, 'id' => $e->voucher_id]),
                    'deposit' => bccomp((string) $e->debit, '0', 3) > 0 ? (string) $e->debit : null,
                    'withdrawal' => bccomp((string) $e->credit, '0', 3) > 0 ? (string) $e->credit : null,
                ])->all(),
                ['voucher' => __('Balance the bank should show'), 'deposit' => $bank, '_bold' => true],
            ],
            decimals: self::decimals($company),
            notes: $open->isEmpty() ? [] : [__(':count entries in the books aren\'t on a submitted bank statement yet (listed below the books balance).', ['count' => $open->count()])],
            subtitle: $company->name.' · '.$account->label().' · '.__('As of :date', ['date' => $date]),
        );
    }

    /** @return array<int, string> the company's bank and cash accounts */
    private function bankAccounts(?int $companyId): array
    {
        return $companyId ? Account::query()->where(['company_id' => $companyId, 'is_group' => false])->whereIn('account_type', ['Bank', 'Cash'])
            ->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all() : [];
    }
}

<?php

namespace App\Selling\Controllers;

use App\Accounting\ChartOfAccounts;
use App\Accounting\GeneralLedger;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Credits;
use App\Selling\PartyAccounts;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer Adjustment (a client, through Aga, 2026-12-30): what a customer owes
 * raised or lowered without an invoice. The customer's receivable account takes
 * one side and the reason's account the other, so the statement and the books
 * agree. Lowered, it settles their oldest unpaid invoices, and what is left stays
 * as their credit; raised, it is owed until a payment's credit is used on it.
 * Money that was really paid is a Payment, not this.
 */
class CustomerAdjustmentController extends DocumentController
{
    public const MORE = 'They Owe More';

    public const LESS = 'They Owe Less';

    public const DIRECTIONS = [self::MORE, self::LESS];

    public const REASONS = ['Opening Balance', 'Bad Debt', 'Goodwill Discount', 'Correction', 'Other'];

    public function __construct(private readonly GeneralLedger $ledger) {}

    public function prepare(array $data): array
    {
        // Worked out on submit, never typed or copied from an amended document.
        $data['outstanding_amount'] = $data['credit_used'] = '0';
        $data['advances'] = [];
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        if (! $company) {
            return $data;
        }
        if (blank($data['account_id'] ?? null) && filled($data['reason'] ?? null)) {
            $data['account_id'] = self::usualAccount($company, (string) $data['reason']);
        }
        if (blank($data['cost_center_id'] ?? null)) {
            $data['cost_center_id'] = $company->default_cost_center_id;
        }
        if (filled($data['customer_id'] ?? null)) {
            $data['receivable_account_id'] = PartyAccounts::receivable($company, (int) $data['customer_id']);
            $data['balance_before'] = self::balance($company->id, (int) $data['customer_id']);
            $data['balance_after'] = bcadd($data['balance_before'], self::change($data['direction'] ?? null, Decimal::of($data['amount'] ?? null) ?? '0'), 3);
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        if (! Decimal::is($data['amount'] ?? null) || bccomp((string) $data['amount'], '0', 3) <= 0) {
            $errors['amount'] = __('Enter an amount more than 0. To lower what the customer owes, choose "They Owe Less" instead of a minus sign.');
        }
        $account = filled($data['account_id'] ?? null) ? Account::query()->find($data['account_id']) : null;
        if (! $account) {
            $errors['account_id'] = __('Choose the account for this reason, e.g. Opening Balance Equity for an old balance or an expense account for a bad debt. Zanix suggests it again next time.');
        } elseif ((int) $account->company_id !== (int) $data['company_id'] || $account->is_group || ! in_array($account->root_type, ['Income', 'Expense', 'Equity'], true)) {
            $errors['account_id'] = __('Choose an income, expense or equity account of this company that isn\'t a group. For money the customer paid or was paid back, make a Payment or a return instead.');
        }
        if (blank($data['receivable_account_id'] ?? null)) {
            $errors['company_id'] = __('Set the company\'s receivable account (Setup → Company → Selling and Buying) first.');
        }
        if (in_array($data['reason'] ?? null, ['Correction', 'Other'], true) && blank($data['remarks'] ?? null)) {
            $errors['remarks'] = __('Say why the balance is changed, so anyone reading it later understands.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $customer = (int) $document->customer_id;
        DB::table('customers')->where('id', $customer)->lockForUpdate()->value('id');
        $amount = (string) $document->amount;
        $more = $document->direction === self::MORE;
        // The customer may have been invoiced, paid or moved to another account since it was saved.
        $receivable = (int) PartyAccounts::receivable($company, $customer);
        $before = self::balance($company->id, $customer);

        $remarks = trim(__((string) $document->reason).(filled($document->remarks) ? ': '.$document->remarks : ''));
        $line = fn (int $account, bool $debit) => ['account_id' => $account, 'debit' => $debit ? $amount : '0', 'credit' => $debit ? '0' : $amount,
            'cost_center_id' => $document->cost_center_id ?: $company->default_cost_center_id, 'remarks' => $remarks];
        $this->ledger->post($document, $company->id, $document->posting_date->toDateString(), [
            $line($receivable, $more) + ['party_type' => 'customer', 'party_id' => $customer],
            $line((int) $document->account_id, ! $more),
        ], auth()->user());

        DB::table('customer_adjustments')->where('id', $document->getKey())->update([
            'receivable_account_id' => $receivable, 'balance_before' => $before, 'balance_after' => bcadd($before, self::change($document->direction, $amount), 3),
            'outstanding_amount' => $more ? $amount : '0', 'credit_used' => '0',
        ]);
        if (! $more) {
            app(Credits::class)->applySource('customer_adjustment', (int) $document->getKey(), quiet: true);
        }
        $document->refresh();
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
        if ($document->direction === self::MORE) {
            app(Credits::class)->releaseInvoice('customer_adjustment', (int) $document->getKey());
            DB::table('customer_adjustments')->where('id', $document->getKey())->update(['outstanding_amount' => '0']);
        } else {
            app(Credits::class)->releaseSource('customer_adjustment', (int) $document->getKey());
        }
    }

    public function actions(): array
    {
        $may = fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && app(Permissions::class)->can($u, DocType::named('customer_adjustment'), PermissionType::Submit);

        return [
            new DocumentAction('useCredit', __('Use advances and credit'), 'heroicon-o-banknotes',
                fn (Document $d, User $u) => $may($d, $u) && bccomp((string) $d->outstanding_amount, '0', 3) > 0
                    && app(Credits::class)->available('customer_adjustment', (object) $d->getAttributes())->isNotEmpty(),
                fn (Document $d) => app(Credits::class)->apply($d),
                __('The customer\'s earlier payments and credit were used on this, oldest first.')),
            new DocumentAction('allocateCredit', __('Allocate credit to invoices'), 'heroicon-o-banknotes',
                fn (Document $d, User $u) => $may($d, $u) && $d->direction === self::LESS && bccomp((string) $d->amount, (string) $d->credit_used, 3) > 0
                    && app(Credits::class)->owes('customer_adjustment', (object) $d->getAttributes()),
                function (Document $d) {
                    app(Credits::class)->applySource('customer_adjustment', (int) $d->getKey());

                    return $d->refresh();
                },
                __('The credit was used on the oldest unpaid invoices.')),
        ];
    }

    /** What the customer owes the company now, from the books (negative: the company owes them). */
    public static function balance(int $companyId, int $customerId): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['company_id' => $companyId, 'party_type' => 'customer', 'party_id' => $customerId, 'is_cancelled' => false])
            ->selectRaw('coalesce(sum(debit) - sum(credit), 0) as v')->value('v'), '0', 3);
    }

    /** The account last used for this reason in the company; for an opening balance, else the chart's own account for it. */
    public static function usualAccount(Company $company, string $reason): ?int
    {
        $last = DB::table('customer_adjustments as a')->join('accounts as c', 'c.id', '=', 'a.account_id')
            ->where(['a.company_id' => $company->id, 'a.reason' => $reason, 'a.docstatus' => 1, 'c.is_enabled' => true, 'c.is_group' => false])->orderByDesc('a.id')->value('a.account_id');

        return $last ? (int) $last : ($reason === 'Opening Balance' ? ChartOfAccounts::role($company, 'opening_balance')?->id : null);
    }

    private static function change(?string $direction, string $amount): string
    {
        return $direction === self::LESS ? bcmul($amount, '-1', 3) : $amount;
    }
}

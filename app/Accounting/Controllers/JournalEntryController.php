<?php

namespace App\Accounting\Controllers;

use App\Accounting\Assets\Depreciation;
use App\Accounting\ExchangeRates;
use App\Accounting\FiscalYears;
use App\Accounting\GeneralLedger;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Journal entries (spec §6.1): lines in each account's currency, converted at
 * the company's daily rate, balanced exactly in the company's currency,
 * posted on submit and reversed on cancel.
 */
class JournalEntryController extends DocumentController
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly GeneralLedger $ledger,
        private readonly DocumentService $documents,
    ) {}

    public function prepare(array $data): array
    {
        $company = isset($data['company_id']) ? Company::query()->find($data['company_id']) : null;
        $accounts = Account::query()->whereIn('id', array_filter(array_column($data['accounts'] ?? [], 'account_id')))->get()->keyBy('id');
        $totalDebit = $totalCredit = '0';

        foreach ($data['accounts'] ?? [] as $i => $row) {
            $account = $accounts->get($row['account_id'] ?? null);
            $debit = Decimal::is($row['debit_in_account_currency'] ?? null) ? (string) $row['debit_in_account_currency'] : '0';
            $credit = Decimal::is($row['credit_in_account_currency'] ?? null) ? (string) $row['credit_in_account_currency'] : '0';

            $rate = '1';
            if ($company && $account && $account->account_currency_id && $account->account_currency_id !== $company->default_currency_id) {
                $rate = Decimal::is($row['exchange_rate'] ?? null) && bccomp((string) $row['exchange_rate'], '0', 9) > 0
                    ? (string) $row['exchange_rate']
                    : $this->rates->rate($company->id, $account->account_currency_id, $company->default_currency_id, $data['posting_date'] ?? now(), "accounts.{$i}.exchange_rate")['rate'];
            }

            $data['accounts'][$i]['exchange_rate'] = $rate;
            $data['accounts'][$i]['debit'] = ExchangeRates::convert($debit, $rate);
            $data['accounts'][$i]['credit'] = ExchangeRates::convert($credit, $rate);
            $totalDebit = bcadd($totalDebit, $data['accounts'][$i]['debit'], 3);
            $totalCredit = bcadd($totalCredit, $data['accounts'][$i]['credit'], 3);
        }

        $data['total_debit'] = $totalDebit;
        $data['total_credit'] = $totalCredit;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $rows = $data['accounts'] ?? [];
        $accounts = Account::query()->whereIn('id', array_column($rows, 'account_id'))->get()->keyBy('id');
        $errors = [];

        if (count($rows) < 2) {
            $errors['accounts'] = __('A journal entry needs at least two lines: one debit and one credit.');
        }

        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $account = $accounts->get($row['account_id']);
            $debit = (string) ($row['debit_in_account_currency'] ?? '0') ?: '0';
            $credit = (string) ($row['credit_in_account_currency'] ?? '0') ?: '0';

            if (! $account || $account->company_id !== (int) $data['company_id']) {
                $errors["accounts.{$i}.account_id"] = __('Row :n: this account belongs to another company.', ['n' => $n]);
            } elseif ($account->is_group) {
                $errors["accounts.{$i}.account_id"] = __('Row :n: :account is a group; choose an account inside it.', ['n' => $n, 'account' => $account->label()]);
            }

            if (bccomp($debit, '0', 3) !== 0 && bccomp($credit, '0', 3) !== 0) {
                $errors["accounts.{$i}.credit_in_account_currency"] = __('Row :n: a line is either a debit or a credit, not both. Split it into two lines.', ['n' => $n]);
            } elseif (bccomp($debit, '0', 3) === 0 && bccomp($credit, '0', 3) === 0) {
                $errors["accounts.{$i}.debit_in_account_currency"] = __('Row :n: enter a debit or a credit amount.', ['n' => $n]);
            } elseif (bccomp($debit, '0', 3) < 0 || bccomp($credit, '0', 3) < 0) {
                $errors["accounts.{$i}.debit_in_account_currency"] = __('Row :n: amounts can\'t be negative; use the other column instead.', ['n' => $n]);
            }
        }

        if (! $errors && bccomp((string) $data['total_debit'], (string) $data['total_credit'], 3) !== 0) {
            $errors['accounts'] = __('Total debit (:debit) and total credit (:credit) must be equal; the difference is :difference. Amounts are never rounded, so adjust a line.', [
                'debit' => $data['total_debit'], 'credit' => $data['total_credit'], 'difference' => ltrim(bcsub((string) $data['total_debit'], (string) $data['total_credit'], 3), '-'),
            ]);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function onSubmit(Document $document): void
    {
        $lines = $this->documents->rows($document, 'accounts')->map(fn (Document $row) => [
            'account_id' => (int) $row->account_id,
            'cost_center_id' => $row->cost_center_id ?: Company::query()->whereKey($document->company_id)->value('default_cost_center_id'),
            'debit' => (string) ($row->debit ?? '0'),
            'credit' => (string) ($row->credit ?? '0'),
            'debit_in_account_currency' => (string) ($row->debit_in_account_currency ?? '0'),
            'credit_in_account_currency' => (string) ($row->credit_in_account_currency ?? '0'),
            'exchange_rate' => (string) ($row->exchange_rate ?? '1'),
            'remarks' => $row->user_remark ?: $document->user_remark,
            'voucher_detail_id' => $row->getKey(),
        ])->all();

        $this->ledger->post($document, (int) $document->company_id, $document->posting_date->toDateString(), $lines, auth()->user());
    }

    public function beforeCancel(Document $document): void
    {
        app(FiscalYears::class)->requireOpen((int) $document->company_id, $document->posting_date, cancelling: true);
        if (app(Depreciation::class)->isUnlinkedScrap($document)) {
            throw ValidationException::withMessages(['docstatus' => __('This entry scrapped an asset before scrapping could be undone, so cancelling it would leave the asset scrapped with its value back in the books. Post a correcting journal entry instead.')]);
        }
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
        app(Depreciation::class)->unpost($document);
    }
}

<?php

namespace App\Accounting\Controllers;

use App\Accounting\GeneralLedger;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Spending from a petty cash box (spec §6.1): each expense line is charged, the box's cash goes down. */
class PettyCashVoucherController extends DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
    ) {}

    public function prepare(array $data): array
    {
        $box = DB::table('petty_cash_boxes')->find($data['petty_cash_box_id'] ?? null);
        $data['company_id'] = $box?->company_id;
        $total = '0';
        foreach ($data['expenses'] ?? [] as $i => $line) {
            if (blank($line['cost_center_id'] ?? null)) {
                $data['expenses'][$i]['cost_center_id'] = $box?->cost_center_id;
            }
            $total = bcadd($total, Decimal::is($line['amount'] ?? null) ? (string) $line['amount'] : '0', 3);
        }
        $data['total'] = $total;

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $box = DB::table('petty_cash_boxes')->find($data['petty_cash_box_id'] ?? null);
        if (! $box || ! $box->is_enabled) {
            throw ValidationException::withMessages(['petty_cash_box_id' => __('Choose an enabled petty cash box.')]);
        }
        $errors = [];
        foreach ($data['expenses'] ?? [] as $i => $line) {
            $account = Account::query()->find($line['account_id'] ?? null);
            if (! $account || $account->company_id !== (int) $box->company_id || $account->is_group || $account->root_type !== 'Expense') {
                $errors["expenses.{$i}.account_id"] = __('Row :n: choose an expense account of the box\'s company (not a group).', ['n' => $i + 1]);
            }
            if (! Decimal::is($line['amount'] ?? null) || bccomp((string) $line['amount'], '0', 3) <= 0) {
                $errors["expenses.{$i}.amount"] = __('Row :n: the amount must be more than 0.', ['n' => $i + 1]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        $box = DB::table('petty_cash_boxes')->where('id', $document->petty_cash_box_id)->lockForUpdate()->first();
        $balance = PettyCashBoxController::balance((int) $box->account_id);
        if (bccomp((string) $document->total, $balance, 3) > 0) {
            throw ValidationException::withMessages(['expenses' => __('The box :box has only :balance, less than :total. Top it up first (open the box, Top up).', [
                'box' => $box->box_name, 'balance' => $balance, 'total' => (string) $document->total,
            ])]);
        }
    }

    public function onSubmit(Document $document): void
    {
        $box = DB::table('petty_cash_boxes')->find($document->petty_cash_box_id);
        $company = Company::query()->findOrFail($box->company_id);
        $lines = $this->documents->rows($document, 'expenses')->map(fn ($l) => [
            'account_id' => (int) $l->account_id, 'debit' => (string) $l->amount, 'credit' => '0',
            'cost_center_id' => $l->cost_center_id ?: $company->default_cost_center_id, 'remarks' => $l->description,
        ])->all();
        $lines[] = ['account_id' => (int) $box->account_id, 'debit' => '0', 'credit' => (string) $document->total,
            'cost_center_id' => $box->cost_center_id ?: $company->default_cost_center_id, 'remarks' => $document->paid_to];

        $this->ledger->post($document, $company->id, $document->posting_date->toDateString(), $lines, auth()->user());
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
    }
}

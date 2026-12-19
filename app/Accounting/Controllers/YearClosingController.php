<?php

namespace App\Accounting\Controllers;

use App\Accounting\Assets\Depreciation;
use App\Accounting\GeneralLedger;
use App\Accounting\YearClosing;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Permissions\SecurityLog;
use Illuminate\Validation\ValidationException;

/**
 * Year Closing (spec §6.1). Submitting posts the closing entry and closes
 * the year; cancelling is how an administrator reopens it on purpose: the
 * closing entry is reversed and the reopening is logged. Closing again
 * (amend, then submit) builds a fresh closing entry from the ledger.
 */
class YearClosingController extends DocumentController
{
    public function __construct(
        private readonly YearClosing $closing,
        private readonly GeneralLedger $ledger,
        private readonly SecurityLog $log,
    ) {}

    public function prepare(array $data): array
    {
        $year = filled($data['fiscal_year_id'] ?? null) ? FiscalYear::query()->find($data['fiscal_year_id']) : null;

        if ($year) {
            $data['posting_date'] = $year->year_end_date->toDateString();
            $data['net_profit'] = $this->closing->netProfit($year);
        }
        if (empty($data['split_among_partners']) && blank($data['closing_account_id'] ?? null) && filled($data['company_id'] ?? null)) {
            $data['closing_account_id'] = $this->closing->resultAccountId(Company::query()->findOrFail($data['company_id']), (string) ($data['net_profit'] ?? '0'));
        }

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $company = Company::query()->findOrFail($data['company_id']);
        $year = FiscalYear::query()->find($data['fiscal_year_id']);

        if (! $year || $year->company_id !== $company->id) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('This fiscal year belongs to another company. Choose one of :company\'s years.', ['company' => $company->name])]);
        }

        YearClosing::checkClosingAccount(filled($data['closing_account_id'] ?? null) ? Account::query()->find($data['closing_account_id']) : null, $company->id);
    }

    public function beforeSubmit(Document $document): void
    {
        $year = FiscalYear::query()->lockForUpdate()->findOrFail($document->fiscal_year_id);

        if ($year->is_closed) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('Fiscal year :year is already closed.', ['year' => $year->year_name])]);
        }
        if ($year->year_end_date->isAfter(now()->startOfDay())) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('Fiscal year :year ends on :date. Close it after that date.', ['year' => $year->year_name, 'date' => $year->year_end_date->toDateString()])]);
        }

        $earlier = FiscalYear::query()->where(['company_id' => $year->company_id, 'is_closed' => false])
            ->where('year_end_date', '<', $year->year_start_date)->orderBy('year_start_date')->first();
        if ($earlier) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('Fiscal year :earlier is still open. Years are closed in order, so close :earlier first.', ['earlier' => $earlier->year_name])]);
        }

        // Depreciation due in the year belongs in its result: post what is still waiting before working the result out.
        app(Depreciation::class)->postDueForYear($year);

        // Pick the result account again (the result may have changed sign since the draft was saved),
        // then check the receivers, so a wrong setting is reported before anything is posted.
        $company = Company::query()->findOrFail($document->company_id);
        $net = $this->closing->netProfit($year);
        if (! $document->split_among_partners && $this->closing->isAutomatic($company, $document->closing_account_id ? (int) $document->closing_account_id : null)) {
            $document->forceFill(['closing_account_id' => $this->closing->resultAccountId($company, $net)])->save();
        }
        $this->closing->receivers($company, $net, (bool) $document->split_among_partners, $document->closing_account_id ?: null);
    }

    public function onSubmit(Document $document): void
    {
        $company = Company::query()->findOrFail($document->company_id);
        $year = FiscalYear::query()->findOrFail($document->fiscal_year_id);

        $document->forceFill(['net_profit' => $this->closing->netProfit($year)])->save();

        $lines = $this->closing->lines($company, $year, (bool) $document->split_among_partners, $document->closing_account_id ?: null);
        if ($lines) {
            $this->ledger->post($document, $company->id, $year->year_end_date->toDateString(), $lines, auth()->user());
        }

        $year->forceFill(['is_closed' => true])->save();
        $this->log->record(SecurityLog::FISCAL_YEAR_CLOSED, ['company' => $company->name, 'fiscal_year' => $year->year_name, 'voucher' => $document->name, 'net_profit' => $document->net_profit]);
    }

    public function beforeCancel(Document $document): void
    {
        $year = FiscalYear::query()->lockForUpdate()->findOrFail($document->fiscal_year_id);

        $later = FiscalYear::query()->where(['company_id' => $year->company_id, 'is_closed' => true])
            ->where('year_start_date', '>', $year->year_end_date)->orderByDesc('year_start_date')->first();
        if ($later) {
            throw ValidationException::withMessages(['fiscal_year_id' => __('Fiscal year :later is closed too. Years are reopened newest first, so reopen :later first.', ['later' => $later->year_name])]);
        }
    }

    public function onCancel(Document $document): void
    {
        $year = FiscalYear::query()->findOrFail($document->fiscal_year_id);

        // Reopen first: the reversal is dated in this year.
        $year->forceFill(['is_closed' => false])->save();
        $this->ledger->reverse($document, auth()->user());

        $this->log->record(SecurityLog::FISCAL_YEAR_REOPENED, ['company' => Company::query()->whereKey($document->company_id)->value('name'), 'fiscal_year' => $year->year_name, 'voucher' => $document->name]);
    }
}

<?php

namespace App\Dashboard;

use App\Crm\CrmDocTypes;
use App\Documents\DocumentUrls;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Navigation\Screens;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportRegistry;
use App\Reports\ReportUrls;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The figures on the home dashboard (spec §4.13), for one user: only what
 * their roles may read, and only the records their restrictions allow. Money
 * is for the user's company, in its currency; to-dos count every company.
 */
class HomeFigures
{
    /** Supplier bills due within this many days are a to-do. */
    public const BILLS_DAYS = 7;

    /** Cheques in hand dated within this many days are a to-do. */
    public const CHEQUE_DAYS = 3;

    private ?Company $company = null;

    public function __construct(private readonly User $user) {}

    public static function forCurrentUser(): ?self
    {
        $user = auth()->user();

        return $user instanceof User ? new self($user) : null;
    }

    public function can(string $doctype, PermissionType $permission = PermissionType::Read): bool
    {
        $docType = DocType::query()->where('name', $doctype)->first();

        return $docType !== null && app(Permissions::class)->can($this->user, $docType, $permission);
    }

    public function canReport(string $key): bool
    {
        $report = ReportRegistry::find($key);

        return $report !== null && ReportRegistry::canOpen($this->user, $report);
    }

    /** The user's company, when they may see it. */
    public function company(): ?Company
    {
        if ($this->company === null) {
            $allowed = app(Permissions::class)->allowedIds($this->user, DocType::named('company'));
            $company = $this->user->currentCompany();
            if ($company && $allowed !== null && ! in_array($company->id, $allowed, true)) {
                $company = Company::query()->whereKey($allowed)->orderBy('id')->first();
            }
            $this->company = $company?->loadMissing('defaultCurrency');
        }

        return $this->company;
    }

    /** An amount in the company's currency, e.g. "IQD 1,250,000". */
    public function money(string $amount): string
    {
        $currency = $this->company()?->defaultCurrency;

        return trim(($currency?->code ?? '').' '.Money::format($amount, (int) ($currency?->fraction_digits ?? 0)));
    }

    /** Submitted sales (less returns) between two dates, in the company's currency. */
    public function sales(string $from, string $to): string
    {
        return (string) $this->companyRows('sales_invoice')->where('docstatus', 1)->whereBetween('posting_date', [$from, $to])
            ->selectRaw('coalesce(sum(base_grand_total), 0) as total')->value('total');
    }

    /** @return array<string, string> month ("2026-10") => sales, the last $months months up to this one */
    public function monthlySales(int $months = 12): array
    {
        $start = now()->startOfMonth()->subMonths($months - 1);
        $totals = $this->companyRows('sales_invoice')->where('docstatus', 1)->where('posting_date', '>=', $start->toDateString())
            ->selectRaw("to_char(posting_date, 'YYYY-MM') as month, sum(base_grand_total) as total")->groupByRaw("to_char(posting_date, 'YYYY-MM')")
            ->pluck('total', 'month');

        return collect(range(0, $months - 1))->mapWithKeys(fn (int $i) => [$key = $start->copy()->addMonths($i)->format('Y-m') => (string) ($totals[$key] ?? '0')])->all();
    }

    /** What customers ("sales") or suppliers ("purchase") still owe or are owed, in the company's currency. */
    public function outstanding(string $kind): string
    {
        $invoices = (string) $this->companyRows($kind.'_invoice')->where('docstatus', 1)->where('outstanding_amount', '!=', 0)
            ->selectRaw('coalesce(round(sum(outstanding_amount * conversion_rate), 3), 0) as total')->value('total');

        // Balances raised without an invoice (Customer Adjustment) are owed too.
        return $kind === 'sales' ? bcadd($invoices, (string) $this->companyRows('customer_adjustment')->where('docstatus', 1)->sum('outstanding_amount'), 3) : $invoices;
    }

    /** Money in cash and bank accounts today, in the company's currency. */
    public function cashAndBank(): string
    {
        $company = $this->company();

        return (string) DB::table('gl_entries as g')->join('accounts as a', 'a.id', '=', 'g.account_id')
            ->where(['g.company_id' => $company?->id, 'g.is_cancelled' => false])->whereIn('a.account_type', ['Cash', 'Bank'])
            ->where('g.posting_date', '<=', now()->toDateString())
            ->selectRaw('coalesce(sum(g.debit - g.credit), 0) as total')->value('total');
    }

    /**
     * Things waiting for this user, only those with something to do.
     *
     * @return list<array{key: string, label: string, url: string}>
     */
    public function todos(): array
    {
        $today = now()->toDateString();
        $todos = [];

        if ($this->can('sales_invoice') && ($n = $this->rows('sales_invoice')->where('docstatus', 1)->where('outstanding_amount', '>', 0)->where('due_date', '<', $today)->count())) {
            $todos[] = ['key' => 'overdue_invoices', 'label' => trans_choice(':count customer invoice is overdue.|:count customer invoices are overdue.', $n),
                'url' => $this->canReport('accounts-receivable') ? ReportUrls::show('accounts-receivable') : DocumentUrls::list('sales_invoice')];
        }
        if ($this->can('purchase_invoice') && ($n = $this->rows('purchase_invoice')->where('docstatus', 1)->where('outstanding_amount', '>', 0)
            ->where('due_date', '<=', now()->addDays(self::BILLS_DAYS)->toDateString())->count())) {
            $todos[] = ['key' => 'bills_due', 'label' => trans_choice(':count supplier bill is due within :days days or overdue.|:count supplier bills are due within :days days or overdue.', $n, ['days' => self::BILLS_DAYS]),
                'url' => $this->canReport('accounts-payable') ? ReportUrls::show('accounts-payable') : DocumentUrls::list('purchase_invoice')];
        }
        if ($this->can('cheque') && ($n = $this->rows('cheque')->where('status', 'In Hand')->where('cheque_date', '<=', now()->addDays(self::CHEQUE_DAYS)->toDateString())->count())) {
            $todos[] = ['key' => 'cheques_due', 'label' => trans_choice(':count cheque in hand is due within :days days.|:count cheques in hand are due within :days days.', $n, ['days' => self::CHEQUE_DAYS]),
                'url' => DocumentUrls::list('cheque')];
        }
        if ($this->can('lead') && ($n = $this->rows('lead')->where('owner_id', $this->user->id)->whereIn('stage', CrmDocTypes::OPEN)->where('next_follow_up', '<=', $today)->count())) {
            $todos[] = ['key' => 'follow_ups', 'label' => trans_choice('You have :count lead to follow up today.|You have :count leads to follow up today.', $n),
                'url' => Screens::appPage('crm_pipeline', $this->user)?->url ?? DocumentUrls::list('lead')];
        }
        $drafts = [
            'sales_invoice' => ':count draft sales invoice is waiting to be submitted.|:count draft sales invoices are waiting to be submitted.',
            'purchase_invoice' => ':count draft purchase invoice is waiting to be submitted.|:count draft purchase invoices are waiting to be submitted.',
        ];
        foreach ($drafts as $doctype => $label) {
            if ($this->can($doctype, PermissionType::Submit) && ($n = $this->rows($doctype)->where('docstatus', 0)->count())) {
                $todos[] = ['key' => 'drafts_'.$doctype, 'label' => trans_choice($label, $n),
                    'url' => DocumentUrls::list($doctype)];
            }
        }

        return $todos;
    }

    /** A doc type's records the user may see. */
    private function rows(string $doctype): Builder
    {
        $docType = DocType::named($doctype);

        return app(Permissions::class)->scope(Document::for($docType)->newQuery(), $docType, $this->user)->toBase();
    }

    private function companyRows(string $doctype): Builder
    {
        return $this->rows($doctype)->where('company_id', $this->company()?->id);
    }

    /** "Oct 2026" for a "2026-10" month key, in the user's language. */
    public static function monthLabel(string $month): string
    {
        return Carbon::createFromFormat('Y-m-d', $month.'-01')->locale(app()->getLocale())->translatedFormat('M Y');
    }
}

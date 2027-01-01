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
use Illuminate\Support\Str;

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

    /** @var array{not_due: string, b30: string, b60: string, over60: string, late: string, count: int}|null */
    private ?array $aging = null;

    public function __construct(private readonly User $user) {}

    public static function forCurrentUser(): ?self
    {
        $user = auth()->user();

        return $user instanceof User ? new self($user) : null;
    }

    public function can(string $doctype, PermissionType $permission = PermissionType::Read): bool
    {
        $docType = DocType::byName($doctype);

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
        return trim(($this->company()?->defaultCurrency?->code ?? '').' '.$this->amount($amount));
    }

    /** The same without the currency, where the heading already names it. */
    public function amount(string $amount): string
    {
        return Money::format($amount, (int) ($this->company()?->defaultCurrency?->fraction_digits ?? 0));
    }

    /** "25 January", in the user's language. */
    public static function day(string $date): string
    {
        return Carbon::parse($date)->locale(app()->getLocale())->translatedFormat('j F');
    }

    public static function daysLate(string $due): int
    {
        return max(0, (int) Carbon::parse($due)->startOfDay()->diffInDays(now()->startOfDay(), false));
    }

    /** Submitted sales (less returns) between two dates, in the company's currency. */
    public function sales(string $from, string $to): string
    {
        return (string) $this->companyRows('sales_invoice')->where('docstatus', 1)->whereBetween('posting_date', [$from, $to])
            ->selectRaw('coalesce(sum(base_grand_total), 0) as total')->value('total');
    }

    /** @return array<string, string> month ("2026-10") => sales, the last $months months up to this one */
    public function monthlySales(int $months = 6): array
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
        return (string) DB::query()->fromSub($this->owed($kind), 'o')->selectRaw('coalesce(sum(o.amount), 0) as total')->value('total');
    }

    /**
     * Every amount still owed, in the company's currency, with the day it falls due. An invoice in instalments or
     * terms is one row per part, as on Accounts Receivable. Balances raised without an invoice (Customer Adjustment)
     * are owed from their date.
     */
    public function owed(string $kind): Builder
    {
        $doctype = $kind.'_invoice';
        $invoices = $this->companyRows($doctype)->where('docstatus', 1)->where('outstanding_amount', '!=', 0)
            ->select(['id', 'name', ($kind === 'sales' ? 'customer_id' : 'supplier_id').' as party_id', 'due_date', 'posting_date', 'outstanding_amount', 'conversion_rate']);
        $parts = DB::table('payment_schedules')->where('parent_type', $doctype)->where('outstanding', '>', 0);

        $owed = DB::query()->fromSub($invoices, 'i')
            ->leftJoinSub((clone $parts)->groupBy('parent_id')->selectRaw('parent_id, sum(outstanding) as total'), 't', fn ($j) => $j->on('t.parent_id', '=', 'i.id')->on('t.total', '=', 'i.outstanding_amount'))
            ->leftJoinSub($parts->select(['parent_id', 'due_date', 'outstanding']), 's', 's.parent_id', '=', 't.parent_id')
            ->selectRaw("i.id, i.name, '{$doctype}' as doctype, i.party_id, coalesce(s.due_date, i.due_date, i.posting_date) as due, round(coalesce(s.outstanding, i.outstanding_amount) * i.conversion_rate, 3) as amount");

        return $kind !== 'sales' ? $owed : $owed->unionAll($this->companyRows('customer_adjustment')->where('docstatus', 1)->where('outstanding_amount', '!=', 0)
            ->selectRaw("id, name, 'customer_adjustment', customer_id, posting_date, outstanding_amount"));
    }

    /**
     * What customers owe by how late it is, in the company's currency.
     *
     * @return array{not_due: string, b30: string, b60: string, over60: string, late: string, count: int}
     */
    public function aging(): array
    {
        if ($this->aging !== null) {
            return $this->aging;
        }
        $today = now()->toDateString();
        $row = DB::query()->fromSub($this->owed('sales'), 'o')->selectRaw(
            'coalesce(sum(amount) filter (where due >= ?::date), 0) as not_due, coalesce(sum(amount) filter (where due < ?::date and due >= ?::date - 30), 0) as b30,
            coalesce(sum(amount) filter (where due < ?::date - 30 and due >= ?::date - 60), 0) as b60, coalesce(sum(amount) filter (where due < ?::date - 60), 0) as over60,
            coalesce(sum(amount) filter (where due < ?::date), 0) as late, count(distinct doctype || id) filter (where due < ?::date) as count', array_fill(0, 8, $today))->first();

        return $this->aging = ['count' => (int) $row->count] + array_map('strval', (array) $row);
    }

    /** Supplier bills due from today to $days days from now, in the company's currency. */
    public function billsDue(int $days): string
    {
        return (string) DB::query()->fromSub($this->owed('purchase'), 'o')->where('o.due', '<=', now()->addDays($days)->toDateString())
            ->selectRaw('coalesce(sum(o.amount), 0) as total')->value('total');
    }

    /**
     * The customers to ask first: the latest payers, then those whose day comes next. A late customer's amount is
     * what is late; "invoice" is their oldest late invoice.
     *
     * @return list<array{id: int, customer: string, due: string, late: bool, amount: string, invoice: ?int}>
     */
    public function whoOwes(int $limit = 5): array
    {
        $today = now()->toDateString();

        return DB::query()->fromSub($this->owed('sales'), 'o')->join('customers as c', 'c.id', '=', 'o.party_id')->groupBy('c.id', 'c.customer_name')
            ->havingRaw('sum(o.amount) > 0')->orderByRaw('min(o.due)')->orderByRaw('sum(o.amount) desc')->limit($limit)
            ->selectRaw("c.id, c.customer_name as customer, min(o.due) as due, min(o.due) < ?::date as late,
                case when min(o.due) < ?::date then sum(o.amount) filter (where o.due < ?::date) else sum(o.amount) end as amount,
                (array_agg(o.id order by o.due, o.id) filter (where o.due < ?::date and o.doctype = 'sales_invoice'))[1] as invoice", [$today, $today, $today, $today])
            ->get()->map(fn (object $row) => (array) $row)->all();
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
     * The same money in the currencies it is kept in, the largest part first.
     *
     * @return list<string> e.g. ["USD 30,210.00", "IQD 27,000,000"]
     */
    public function cashByCurrency(): array
    {
        return DB::table('gl_entries as g')->join('accounts as a', 'a.id', '=', 'g.account_id')->join('currencies as c', 'c.id', '=', 'g.account_currency_id')
            ->where(['g.company_id' => $this->company()?->id, 'g.is_cancelled' => false])->whereIn('a.account_type', ['Cash', 'Bank'])
            ->where('g.posting_date', '<=', now()->toDateString())->groupBy('c.code', 'c.fraction_digits')
            ->havingRaw('sum(g.debit_in_account_currency - g.credit_in_account_currency) <> 0')->orderByRaw('abs(sum(g.debit - g.credit)) desc')
            ->selectRaw('c.code, c.fraction_digits, sum(g.debit_in_account_currency - g.credit_in_account_currency) as total')
            ->get()->map(fn (object $row) => $row->code.' '.Money::format((string) $row->total, (int) $row->fraction_digits))->all();
    }

    /**
     * Things waiting for this user, only those with something to do.
     *
     * @return list<array{key: string, label: string, detail: ?string, late: bool, action: string, url: string}>
     */
    public function todos(): array
    {
        $today = now()->toDateString();
        $todos = [];

        if ($this->can('sales_invoice') && ($due = $this->unpaid('sales_invoice', now()->subDay()->toDateString()))) {
            $days = self::daysLate($due['oldest']);
            $todos[] = ['key' => 'overdue_invoices', 'label' => trans_choice(':count customer invoice is overdue.|:count customer invoices are overdue.', $due['count']),
                'detail' => $due['amount'] ? trans_choice(':amount, the oldest is :count day late|:amount, the oldest is :count days late', $days, ['amount' => $due['amount']])
                    : trans_choice('The oldest is :count day late|The oldest is :count days late', $days),
                'late' => true, 'action' => __('Review'), 'url' => $this->canReport('accounts-receivable') ? ReportUrls::show('accounts-receivable') : DocumentUrls::list('sales_invoice')];
        }
        if ($this->can('purchase_invoice') && ($due = $this->unpaid('purchase_invoice', now()->addDays(self::BILLS_DAYS)->toDateString()))) {
            $late = $due['oldest'] < $today;
            $todos[] = ['key' => 'bills_due', 'label' => trans_choice(':count supplier bill is due within :days days or overdue.|:count supplier bills are due within :days days or overdue.', $due['count'], ['days' => self::BILLS_DAYS]),
                'detail' => Str::ucfirst(implode(', ', array_filter([$due['amount'], $late ? __('the first was due on :date', ['date' => self::day($due['oldest'])]) : __('the first is due on :date', ['date' => self::day($due['oldest'])])]))),
                'late' => $late, 'action' => __('Review'), 'url' => $this->canReport('accounts-payable') ? ReportUrls::show('accounts-payable') : DocumentUrls::list('purchase_invoice')];
        }
        if ($this->can('cheque') && ($n = $this->rows('cheque')->where('status', 'In Hand')->where('cheque_date', '<=', now()->addDays(self::CHEQUE_DAYS)->toDateString())->count())) {
            $todos[] = ['key' => 'cheques_due', 'label' => trans_choice(':count cheque in hand is due within :days days.|:count cheques in hand are due within :days days.', $n, ['days' => self::CHEQUE_DAYS]),
                'detail' => null, 'late' => false, 'action' => __('Review'), 'url' => DocumentUrls::list('cheque')];
        }
        if ($this->can('lead') && ($n = $this->rows('lead')->where('owner_id', $this->user->id)->whereIn('stage', CrmDocTypes::OPEN)->where('next_follow_up', '<=', $today)->count())) {
            $todos[] = ['key' => 'follow_ups', 'label' => trans_choice('You have :count lead to follow up today.|You have :count leads to follow up today.', $n),
                'detail' => null, 'late' => false, 'action' => __('Follow up'), 'url' => Screens::appPage('crm_pipeline', $this->user)?->url ?? DocumentUrls::list('lead')];
        }
        $drafts = [
            'sales_invoice' => ':count draft sales invoice is waiting to be submitted.|:count draft sales invoices are waiting to be submitted.',
            'purchase_invoice' => ':count draft purchase invoice is waiting to be submitted.|:count draft purchase invoices are waiting to be submitted.',
        ];
        foreach ($drafts as $doctype => $label) {
            if ($this->can($doctype, PermissionType::Submit) && ($n = $this->rows($doctype)->where('docstatus', 0)->count())) {
                $todos[] = ['key' => 'drafts_'.$doctype, 'label' => trans_choice($label, $n),
                    'detail' => null, 'late' => false, 'action' => __('Review'), 'url' => DocumentUrls::list($doctype)];
            }
        }

        return $todos;
    }

    /**
     * Unpaid invoices due by a day, in every company the user sees; the amount only when they are all in the user's
     * company, because another company may keep another currency.
     *
     * @return array{count: int, oldest: string, amount: ?string}|null null: none
     */
    private function unpaid(string $doctype, string $until): ?array
    {
        $row = $this->rows($doctype)->where('docstatus', 1)->where('outstanding_amount', '>', 0)->where('due_date', '<=', $until)
            ->selectRaw('count(*) as count, min(due_date) as oldest, sum(outstanding_amount * conversion_rate) as amount, bool_and(company_id = ?) as mine', [$this->company()?->id ?? 0])->first();

        return (int) $row->count === 0 ? null
            : ['count' => (int) $row->count, 'oldest' => (string) $row->oldest, 'amount' => $row->mine ? $this->money((string) $row->amount) : null];
    }

    /** A doc type's records the user may see. */
    private function rows(string $doctype): Builder
    {
        $docType = DocType::named($doctype);

        return app(Permissions::class)->scope(Document::for($docType)->newQuery(), $docType, $this->user)->toBase();
    }

    public function companyRows(string $doctype): Builder
    {
        return $this->rows($doctype)->where('company_id', $this->company()?->id);
    }

    /** "Oct 2026" for a "2026-10" month key, in the user's language. */
    public static function monthLabel(string $month): string
    {
        return Carbon::createFromFormat('Y-m-d', $month.'-01')->locale(app()->getLocale())->translatedFormat('M Y');
    }
}

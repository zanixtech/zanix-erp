<?php

namespace App\Dashboard;

use App\Accounting\ExchangeRates;
use App\Documents\DocumentUrls;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportUrls;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The home page's widgets (spec §4.13), as data for any screen: what each one
 * shows, who may see it, and the order and visibility each person chooses
 * ("Arrange"). A widget with nothing to show is left out, so the dashboard has
 * no empty boxes; the to-do list always shows.
 */
final class DashboardWidgets
{
    /** The standard order: the money, what needs attention, then the cards beside each other. The page shows the reminders inside "Needs attention". */
    public const STANDARD = ['missing_rates', 'expiring_batches', 'business_overview', 'to_do', 'cash_forecast', 'sales_chart', 'who_owes'];

    /** Batches expiring within this many days are listed. */
    public const EXPIRY_DAYS = 30;

    private ?HomeFigures $figures = null;

    /** @var array<string, array<string, mixed>|null> what each widget shows, worked out once a page */
    private array $data = [];

    public function __construct(private readonly User $user) {}

    public static function label(string $key): string
    {
        return match ($key) {
            'missing_rates' => __('Missing exchange rates'),
            'expiring_batches' => __('Batches expiring soon'),
            'business_overview' => __('Your money'),
            'sales_chart' => __('Sales'),
            'to_do' => __('Needs attention'),
            'cash_forecast' => __('Cash in the next :days days', ['days' => CashForecast::DAYS]),
            'who_owes' => __('Who owes you'),
        };
    }

    /**
     * The user's widgets with something to show, in their order, hidden ones left out.
     *
     * @return list<array{key: string, label: string, data: array<string, mixed>}>
     */
    public function visible(): array
    {
        $hidden = $this->user->dashboard['hidden'] ?? [];

        return collect($this->arranged())
            ->reject(fn (string $key) => in_array($key, $hidden, true))
            ->map(fn (string $key) => ($data = $this->data($key)) === null ? null : ['key' => $key, 'label' => self::label($key), 'data' => $data])
            ->filter()->values()->all();
    }

    /**
     * For "Arrange": every widget this user can see, in their order, and whether it shows.
     *
     * @return list<array{key: string, label: string, show: bool}>
     */
    public function arrangement(): array
    {
        $hidden = $this->user->dashboard['hidden'] ?? [];

        return collect($this->arranged())
            ->filter(fn (string $key) => $this->data($key) !== null)
            ->map(fn (string $key) => ['key' => $key, 'label' => self::label($key), 'show' => ! in_array($key, $hidden, true)])
            ->values()->all();
    }

    /** @param  list<array{key?: mixed, show?: mixed}>  $rows  in the chosen order; unknown keys are ignored */
    public function save(array $rows): void
    {
        $rows = collect($rows)->filter(fn ($row) => is_array($row) && in_array($row['key'] ?? null, self::STANDARD, true))->unique('key');

        $this->user->forceFill(['dashboard' => [
            'order' => $rows->pluck('key')->values()->all(),
            'hidden' => $rows->reject(fn ($row) => filter_var($row['show'] ?? true, FILTER_VALIDATE_BOOL))->pluck('key')->values()->all(),
        ]])->save();
    }

    public function reset(): void
    {
        $this->user->forceFill(['dashboard' => null])->save();
    }

    /**
     * Every widget in the user's order; ones they haven't placed (e.g. new in an update) keep the standard order after them.
     *
     * @return list<string>
     */
    public function arranged(): array
    {
        $position = array_flip($this->user->dashboard['order'] ?? []);

        return collect(self::STANDARD)
            ->map(fn (string $key, int $i) => [$key, $position[$key] ?? count($position) + $i])
            ->sortBy(fn (array $w) => $w[1])->map(fn (array $w) => $w[0])->values()->all();
    }

    /** @return array<string, mixed>|null what the widget shows; null when there is nothing for this user */
    public function data(string $key): ?array
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $this->data[$key] = match ($key) {
            'missing_rates' => ($r = $this->missingRates()) ? ['reminders' => $r] : null,
            'expiring_batches' => ($b = $this->expiringBatches()) ? ['batches' => $b, 'reportUrl' => ReportUrls::show('batch-balance')] : null,
            'business_overview' => $this->money(),
            'cash_forecast' => $this->cashForecast(),
            'who_owes' => $this->whoOwes(),
            'sales_chart' => $this->salesChart(),
            'to_do' => ['items' => $this->figures()->todos()],
            default => null,
        };
    }

    /**
     * The money strip: cash, plus what customers owe, less what suppliers are owed, and what is left once all is settled
     * (only for someone who sees all three).
     *
     * @return array{currency: string, company: string, parts: list<array{key: string, label: string, value: string, detail: string, url: ?string}>, settled: array{value: string, detail: ?string}|null, rate: array{text: string, url: ?string}|null}|null
     */
    private function money(): ?array
    {
        $figures = $this->figures();
        if ($figures->company() === null) {
            return null;
        }
        $parts = [];
        $left = '0';

        if ($figures->canReport('balance-sheet')) {
            $left = $cash = $figures->cashAndBank();
            $kept = $figures->cashByCurrency();
            $parts[] = ['key' => 'cash', 'label' => __('Cash and bank'), 'value' => $figures->amount($cash), 'detail' => count($kept) > 1 ? implode(' + ', $kept) : __('In cash and bank accounts today'),
                'url' => ReportUrls::show('balance-sheet')];
        }
        if ($figures->can('sales_invoice')) {
            $left = bcadd($left, $owed = $figures->outstanding('sales'), 3);
            $late = $figures->aging()['late'];
            $parts[] = ['key' => 'customers', 'label' => __('Customers owe you'), 'value' => $figures->amount($owed),
                'detail' => bccomp($late, '0', 3) > 0 ? __(':amount of it is overdue', ['amount' => $figures->amount($late)]) : __('Nothing is overdue'),
                'url' => $figures->canReport('accounts-receivable') ? ReportUrls::show('accounts-receivable') : null];
        }
        if ($figures->can('purchase_invoice')) {
            $left = bcsub($left, $owed = $figures->outstanding('purchase'), 3);
            $due = $figures->billsDue(HomeFigures::BILLS_DAYS);
            $parts[] = ['key' => 'suppliers', 'label' => __('You owe suppliers'), 'value' => $figures->amount($owed),
                'detail' => bccomp($due, '0', 3) > 0 ? __(':amount due within :days days', ['amount' => $figures->amount($due), 'days' => HomeFigures::BILLS_DAYS]) : __('Nothing due within :days days', ['days' => HomeFigures::BILLS_DAYS]),
                'url' => $figures->canReport('accounts-payable') ? ReportUrls::show('accounts-payable') : null];
        }
        if ($parts === []) {
            return null;
        }
        $rate = $this->rate();

        return ['currency' => (string) $figures->company()->defaultCurrency?->code, 'company' => $figures->company()->name, 'parts' => $parts,
            'settled' => count($parts) < 3 ? null : ['value' => $figures->money($left),
                'detail' => $rate ? __('About :amount', ['amount' => $rate['code'].' '.Money::format(ExchangeRates::convert($left, $rate['inverse']), $rate['digits'])]) : null],
            'rate' => $rate ? ['text' => $rate['text'], 'url' => $rate['url']] : null];
    }

    /** @return array{code: string, digits: int, inverse: string, text: string, url: ?string}|null the rate to the first other currency the company works in */
    private function rate(): ?array
    {
        $company = $this->figures()->company();
        $rates = app(ExchangeRates::class);
        $other = Currency::query()->find($rates->currenciesInUse($company)[0] ?? 0);
        if (! $other || ! $company->defaultCurrency) {
            return null;
        }
        try {
            $one = $rates->rate($company->id, $other->id, $company->default_currency_id, now());
            $inverse = $rates->rate($company->id, $company->default_currency_id, $other->id, now());
        } catch (ValidationException) {
            return null; // no rate at all yet: "Needs attention" asks for it
        }
        // Written the way people say it: one of the dearer currency.
        [$from, $to, $value] = bccomp($one['rate'], '1', 9) >= 0 ? [$other->code, $company->defaultCurrency->code, $one['rate']] : [$company->defaultCurrency->code, $other->code, $inverse['rate']];
        $what = ['currency' => $company->defaultCurrency->code, 'from' => $from, 'to' => $to, 'rate' => Money::format($value, null), 'date' => HomeFigures::day($one['date'])];
        $today = DB::table('currency_exchanges')->where(['company_id' => $company->id, 'rate_date' => now()->toDateString()])
            ->whereIn('from_currency_id', [$other->id, $company->default_currency_id])->whereIn('to_currency_id', [$other->id, $company->default_currency_id])->value('id');

        return ['code' => $other->code, 'digits' => (int) $other->fraction_digits, 'inverse' => $inverse['rate'],
            'text' => $one['stale'] ? __('Totals in :currency at 1 :from = :rate :to, the rate of :date', $what) : __("Totals in :currency at 1 :from = :rate :to, today's rate", $what),
            'url' => match (true) {
                $today !== null && $this->figures()->can('currency_exchange', PermissionType::Write) => DocumentUrls::edit('currency_exchange', $today),
                $today === null && $this->figures()->can('currency_exchange', PermissionType::Create) => DocumentUrls::create('currency_exchange', ['company_id' => $company->id,
                    'rate_date' => now()->toDateString(), 'from_currency_id' => $other->id, 'to_currency_id' => $company->default_currency_id]),
                default => null,
            }];
    }

    /**
     * Sales this month beside the same days of last month, and the last months as bars.
     *
     * @return array{total: string, month: string, compared: string, months: list<array{label: string, total: float, value: string}>, url: string}|null
     */
    private function salesChart(): ?array
    {
        $figures = $this->figures();
        if ($figures->company() === null || ! $figures->can('sales_invoice')) {
            return null;
        }
        $then = now()->subMonthNoOverflow();
        $now = $figures->sales(now()->startOfMonth()->toDateString(), now()->toDateString());
        $last = $figures->sales($then->copy()->startOfMonth()->toDateString(), $then->toDateString());
        $change = bccomp($last, '0', 3) > 0 ? (int) round((float) bcdiv(bcmul(bcsub($now, $last, 3), '100', 3), $last, 3)) : null;
        $what = ['percent' => abs((int) $change), 'date' => HomeFigures::day($then->toDateString()), 'amount' => $figures->money($last)];

        return [
            'total' => $figures->money($now),
            'month' => now()->locale(app()->getLocale())->translatedFormat('F'),
            'compared' => match (true) {
                $change === null => __('Nothing was sold by :date.', $what),
                $change >= 0 => __(':percent% more than by :date, when it was :amount.', $what),
                default => __(':percent% less than by :date, when it was :amount.', $what),
            },
            'months' => collect($figures->monthlySales())->map(fn (string $total, string $month) => [
                'label' => HomeFigures::monthLabel($month),
                'total' => round((float) $total, 2),
                'value' => $figures->amount($total),
            ])->values()->all(),
            'url' => $figures->canReport('sales-and-discounts') ? ReportUrls::show('sales-and-discounts') : DocumentUrls::list('sales_invoice'),
        ];
    }

    /** @return array<string, mixed>|null the forecast, with its amounts written out */
    private function cashForecast(): ?array
    {
        $forecast = new CashForecast($this->figures());
        if (! $forecast->canSee()) {
            return null;
        }
        $run = $forecast->run();
        $figures = $this->figures();
        $late = $figures->aging();
        $what = ['amount' => $figures->amount($run['short'] ?? '0'), 'date' => HomeFigures::day($run['lowest']['date']), 'late' => $figures->amount($late['late'])];

        return [
            'days' => array_map(fn (array $day) => ['label' => HomeFigures::day($day['date']), 'balance' => (float) $day['balance'], 'value' => $figures->amount($day['balance'])], $run['days']),
            'lowest' => array_search($run['lowest']['date'], array_column($run['days'], 'date'), true),
            'headline' => __('Lowest on :date: :amount', ['amount' => $figures->money($run['lowest']['balance'])] + $what),
            'detail' => implode(' ', array_filter([
                match (true) {
                    $run['short'] !== null && $run['safeLevel'] !== null => __('That is :amount under your safe level.', $what),
                    $run['short'] !== null => __('That is :amount short.', $what),
                    $run['safeLevel'] !== null => __('That stays above your safe level.'),
                    default => __('From what customers owe you, what you owe suppliers and the cheques in hand, each on its day.'),
                },
                $run['covered'] ? __('Collecting the :late that is overdue would cover it.', $what) : null,
            ])),
            // The line under today's date, when there is something to do about it.
            'warning' => $run['short'] === null ? null : implode(' ', array_filter([
                $run['safeLevel'] !== null ? __('Cash dips below your safe level on :date.', $what) : __('Cash runs out on :date.', $what),
                $run['covered'] ? trans_choice('Your overdue invoice would cover it.|Your :count overdue invoices would cover it.', $late['count']) : null,
            ])),
            'safeLevel' => $run['safeLevel'] === null ? null : ['amount' => (float) $run['safeLevel'], 'value' => $figures->amount($run['safeLevel'])],
            'canSet' => $forecast->canSetSafeLevel(),
            'currency' => (string) $figures->company()->defaultCurrency?->code,
        ];
    }

    /** @return array{currency: string, buckets: list<array{key: string, label: string, amount: float, value: string}>, customers: list<array<string, mixed>>, url: string}|null */
    private function whoOwes(): ?array
    {
        $figures = $this->figures();
        if ($figures->company() === null || ! $figures->can('sales_invoice')) {
            return null;
        }
        $aging = $figures->aging();
        $labels = ['not_due' => __('Not due yet'), 'b30' => __('1–30 days late'), 'b60' => __('31–60 days'), 'over60' => __('Over 60 days')];

        return [
            'currency' => (string) $figures->company()->defaultCurrency?->code,
            'buckets' => collect($labels)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'amount' => (float) $aging[$key], 'value' => $figures->amount($aging[$key])])->values()->all(),
            'customers' => array_map(fn (array $row) => [
                'name' => $row['customer'],
                'url' => $figures->can('customer') ? DocumentUrls::edit('customer', $row['id']) : null,
                'late' => $row['late'],
                'status' => $row['late'] ? trans_choice(':count day late|:count days late', HomeFigures::daysLate($row['due'])) : __('Due :date', ['date' => HomeFigures::day($row['due'])]),
                'amount' => $figures->amount($row['amount']),
                // Opens their oldest late invoice with "Send via WhatsApp" ready.
                'remindUrl' => $row['invoice'] ? DocumentUrls::edit('sales_invoice', $row['invoice']).'?send=whatsapp' : null,
            ], $figures->whoOwes()),
            'url' => $figures->canReport('accounts-receivable') ? ReportUrls::show('accounts-receivable') : DocumentUrls::list('customer'),
        ];
    }

    /** @return list<array{company: string, from: string, to: string, rate: ?string, date: ?string, text: string, url: string}> */
    public function missingRates(): array
    {
        $rates = DocType::byName('currency_exchange');
        $permissions = app(Permissions::class);
        if (! $rates || ! $permissions->can($this->user, $rates, PermissionType::Create)) {
            return [];
        }
        $allowed = $permissions->allowedIds($this->user, DocType::named('company'));
        $codes = Currency::query()->pluck('code', 'id');
        $today = now()->toDateString();
        $list = [];

        foreach (Company::query()->when($allowed !== null, fn ($q) => $q->whereKey($allowed))->orderBy('name')->get() as $company) {
            foreach (app(ExchangeRates::class)->missingToday($company) as $missing) {
                $list[] = [
                    'company' => $company->name,
                    'from' => $codes[$missing['currency_id']] ?? '?',
                    'to' => $codes[$company->default_currency_id] ?? '?',
                    'rate' => $missing['rate'],
                    'date' => $missing['date'],
                    'text' => $missing['rate']
                        ? __(':company: no :from → :to rate for today, so :rate from :date is being used.', ['company' => $company->name, 'from' => $codes[$missing['currency_id']] ?? '?', 'to' => $codes[$company->default_currency_id] ?? '?', 'rate' => $missing['rate'], 'date' => $missing['date']])
                        : __(':company: there is no :from → :to rate yet, so entries in :from can\'t be converted.', ['company' => $company->name, 'from' => $codes[$missing['currency_id']] ?? '?', 'to' => $codes[$company->default_currency_id] ?? '?']),
                    'url' => DocumentUrls::create('currency_exchange', [
                        'company_id' => $company->id, 'rate_date' => $today,
                        'from_currency_id' => $missing['currency_id'], 'to_currency_id' => $company->default_currency_id,
                    ]),
                ];
            }
        }

        return $list;
    }

    /** @return list<array{batch_no: string, expiry_date: string, expired: bool, text: string}> */
    public function expiringBatches(): array
    {
        $items = DocType::byName('item');
        $permissions = app(Permissions::class);
        if (! $items || ! $permissions->can($this->user, $items, PermissionType::Read)) {
            return [];
        }
        $companies = $permissions->allowedIds($this->user, DocType::named('company'));
        $today = now()->toDateString();

        return DB::table('stock_ledger_entries as e')
            ->join('batches as b', 'b.id', '=', 'e.batch_id')->join('items', 'items.id', '=', 'e.item_id')->join('warehouses as w', 'w.id', '=', 'e.warehouse_id')
            ->where('e.is_cancelled', false)->whereNotNull('b.expiry_date')->where('b.expiry_date', '<=', now()->addDays(self::EXPIRY_DAYS)->toDateString())
            ->when($companies !== null, fn ($q) => $q->whereIn('e.company_id', $companies))
            ->groupBy('items.name', 'items.item_name', 'b.batch_no', 'b.expiry_date', 'w.warehouse_name')->havingRaw('sum(e.actual_qty) > 0')
            ->orderBy('b.expiry_date')->limit(10)
            ->selectRaw('items.name as code, items.item_name, b.batch_no, b.expiry_date, w.warehouse_name, sum(e.actual_qty) as qty')
            ->get()
            ->map(function (object $b) use ($today) {
                $expired = (string) $b->expiry_date < $today;
                $what = ['item' => $b->code.' · '.$b->item_name, 'batch' => $b->batch_no, 'qty' => rtrim(rtrim(bcadd((string) $b->qty, '0', 6), '0'), '.'),
                    'warehouse' => $b->warehouse_name, 'date' => (string) $b->expiry_date];

                return ['batch_no' => $b->batch_no, 'expiry_date' => (string) $b->expiry_date, 'expired' => $expired,
                    'text' => $expired ? __(':item, batch :batch: :qty in :warehouse expired on :date.', $what) : __(':item, batch :batch: :qty in :warehouse expires on :date.', $what)];
            })->all();
    }

    private function figures(): HomeFigures
    {
        return $this->figures ??= new HomeFigures($this->user);
    }
}

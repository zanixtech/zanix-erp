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
use App\Reports\ReportUrls;
use Illuminate\Support\Facades\DB;

/**
 * The home page's widgets (spec §4.13), as data for any screen: what each one
 * shows, who may see it, and the order and visibility each person chooses
 * ("Arrange"). A widget with nothing to show is left out, so the dashboard has
 * no empty boxes; the to-do list always shows.
 */
final class DashboardWidgets
{
    /** The standard order: reminders that need action first, then the figures, then the to-dos. */
    public const STANDARD = ['missing_rates', 'expiring_batches', 'business_overview', 'sales_chart', 'to_do'];

    /** Batches expiring within this many days are listed. */
    public const EXPIRY_DAYS = 30;

    private ?HomeFigures $figures = null;

    public function __construct(private readonly User $user) {}

    public static function label(string $key): string
    {
        return match ($key) {
            'missing_rates' => __('Missing exchange rates'),
            'expiring_batches' => __('Batches expiring soon'),
            'business_overview' => __('Business at a glance'),
            'sales_chart' => __('Sales per month'),
            'to_do' => __('To do'),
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
        return match ($key) {
            'missing_rates' => ($r = $this->missingRates()) ? ['reminders' => $r] : null,
            'expiring_batches' => ($b = $this->expiringBatches()) ? ['batches' => $b, 'reportUrl' => ReportUrls::show('batch-balance')] : null,
            'business_overview' => $this->businessOverview(),
            'sales_chart' => $this->salesChart(),
            'to_do' => ['items' => $this->figures()->todos()],
            default => null,
        };
    }

    /** @return array{heading: ?string, stats: list<array{label: string, value: string, description: string, trend: ?string, color: string, url: ?string}>}|null */
    public function businessOverview(): ?array
    {
        $figures = $this->figures();
        if ($figures->company() === null) {
            return null;
        }
        $stats = [];

        if ($figures->can('sales_invoice')) {
            $now = $figures->sales(now()->startOfMonth()->toDateString(), now()->toDateString());
            $last = $figures->sales(now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->toDateString());
            $change = bccomp($last, '0', 3) > 0 ? (int) round((float) bcdiv(bcmul(bcsub($now, $last, 3), '100', 3), $last, 3)) : null;
            $stats[] = [
                'label' => __('Sales this month'),
                'value' => $figures->money($now),
                'description' => $change === null ? __('Nothing sold by this day last month')
                    : ($change >= 0 ? __(':percent% more than by this day last month', ['percent' => $change]) : __(':percent% less than by this day last month', ['percent' => -$change])),
                'trend' => $change === null ? null : ($change >= 0 ? 'up' : 'down'),
                'color' => $change === null ? 'gray' : ($change >= 0 ? 'success' : 'danger'),
                'url' => DocumentUrls::list('sales_invoice'),
            ];
            $stats[] = ['label' => __('Customers owe you'), 'value' => $figures->money($figures->outstanding('sales')), 'description' => __('Unpaid sales invoices'),
                'trend' => null, 'color' => 'gray', 'url' => $figures->canReport('accounts-receivable') ? ReportUrls::show('accounts-receivable') : null];
        }
        if ($figures->can('purchase_invoice')) {
            $stats[] = ['label' => __('You owe suppliers'), 'value' => $figures->money($figures->outstanding('purchase')), 'description' => __('Unpaid purchase invoices'),
                'trend' => null, 'color' => 'gray', 'url' => $figures->canReport('accounts-payable') ? ReportUrls::show('accounts-payable') : null];
        }
        if ($figures->canReport('balance-sheet')) {
            $stats[] = ['label' => __('Cash and bank'), 'value' => $figures->money($figures->cashAndBank()), 'description' => __('In cash and bank accounts today'),
                'trend' => null, 'color' => 'gray', 'url' => ReportUrls::show('balance-sheet')];
        }

        return $stats ? ['heading' => $figures->company()->name, 'stats' => $stats] : null;
    }

    /** @return array{description: ?string, months: list<array{label: string, total: float, value: string}>}|null */
    public function salesChart(): ?array
    {
        $figures = $this->figures();
        if ($figures->company() === null || ! $figures->can('sales_invoice')) {
            return null;
        }
        $currency = $figures->company()->defaultCurrency?->code;

        return [
            'description' => $currency ? __('Submitted sales invoices, less returns, in :currency.', ['currency' => $currency]) : null,
            'months' => collect($figures->monthlySales())->map(fn (string $total, string $month) => [
                'label' => HomeFigures::monthLabel($month),
                'total' => round((float) $total, 2),
                'value' => $figures->money($total),
            ])->values()->all(),
        ];
    }

    /** @return list<array{company: string, from: string, to: string, rate: ?string, date: ?string, text: string, url: string}> */
    public function missingRates(): array
    {
        $rates = DocType::query()->where('name', 'currency_exchange')->first();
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
        $items = DocType::query()->where('name', 'item')->first();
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

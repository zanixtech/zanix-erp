<?php

namespace App\Selling;

use App\Accounting\ExchangeRates;
use App\Accounting\Taxes\TaxCalculator;
use App\Inventory\Bundles;
use App\Inventory\StockAccounts;
use App\Metadata\DataTranslations;
use App\Metadata\DocStatus;
use App\Metadata\LinkOptions;
use App\Models\Account;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Reports\ReportRegistry;
use App\Selling\Controllers\CustomerAdjustmentController;
use App\Selling\Controllers\SalesInvoiceController;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What the sales invoice's own form design shows beside the document's fields (Aga, 2027-01-02): what the
 * customer already owes, each line's stock and units, the discounts added up, points, why a manager must
 * approve, and the entries submitting would post. It reads only; every rule stays in SalesInvoiceController.
 * Amounts are plain decimal strings; the screen groups them.
 */
final class SalesInvoiceScreen
{
    private const FOUND = 8;

    public function __construct(private readonly Permissions $permissions, private readonly LinkOptions $links, private readonly PriceLookup $prices) {}

    /** What stays the same while the invoice is typed: what the company uses, its currencies and payment methods. */
    public function props(User $user, ?Document $document): array
    {
        $companies = Company::query()->when($this->allowed($user, 'company') !== null, fn ($q) => $q->whereKey($this->allowed($user, 'company')))->get();
        $methods = DB::table('payment_methods as m')->join('accounts as a', 'a.id', '=', 'm.account_id')->where('m.is_enabled', true)->whereIn('m.company_id', $companies->modelKeys())
            ->when($this->allowed($user, 'payment_method') !== null, fn ($q) => $q->whereIn('m.id', $this->allowed($user, 'payment_method')))
            ->orderBy('m.id')->get(['m.id', 'm.method_name', 'm.company_id', 'm.account_id', 'a.account_currency_id']);
        $accounts = Account::query()->whereIn('id', $methods->pluck('account_id'))->get()->keyBy('id');
        $own = $companies->pluck('default_currency_id', 'id');
        // Currencies a sale can be paid in or priced in, or that have an exchange rate, the company's first.
        $ids = $own->merge($methods->pluck('account_currency_id'))->merge(DB::table('price_lists')->where(['selling' => true, 'is_enabled' => true])->pluck('currency_id'))
            ->merge(DB::table('currency_exchanges')->whereIn('company_id', $companies->modelKeys())->distinct()->pluck('from_currency_id'))->push($document?->currency_id)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $currencies = DB::table('currencies')->whereIn('id', $ids)->get(['id', 'code', 'fraction_digits'])->sortBy(fn ($c) => $ids->search((int) $c->id));

        return [
            'currencies' => $currencies->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->code, 'digits' => (int) $c->fraction_digits])->values()->all(),
            'methods' => $methods->map(fn ($m) => ['id' => (int) $m->id, 'name' => $m->method_name, 'account' => $accounts[$m->account_id]?->displayName(), 'company' => (int) $m->company_id,
                'currency' => (int) ($m->account_currency_id ?: $own[$m->company_id])])->all(),
            'vans' => $this->vans($user, $companies->modelKeys()),
            'uses' => [
                'companies' => $companies->count() > 1,
                'warehouses' => DB::table('warehouses')->where(['is_group' => false, 'is_damaged' => false, 'is_enabled' => true])->count() > 1,
                'loyalty' => DB::table('loyalty_programs')->where('is_enabled', true)->exists(),
                'referral' => DB::table('referral_codes')->where('is_enabled', true)->exists(),
                'territories' => DB::table('customers')->whereNotNull('territory_id')->exists(),
                'salesPersons' => DB::table('sales_persons')->where('is_enabled', true)->exists(),
                'taxes' => $companies->contains('taxes_enabled', true),
            ],
        ];
    }

    /** The vans a sale can be delivered with ("Who delivers?"). */
    private function vans(User $user, array $companies): array
    {
        $names = DataTranslations::map('warehouse', 'warehouse_name');

        return DB::table('warehouses')->where(['is_van' => true, 'is_group' => false, 'is_enabled' => true])->whereIn('company_id', $companies)
            ->when($this->allowed($user, 'warehouse') !== null, fn ($q) => $q->whereIn('id', $this->allowed($user, 'warehouse')))
            ->orderBy('warehouse_name')->limit(LinkOptions::LIMIT)->get(['id', 'warehouse_name', 'sales_rep', 'company_id'])
            ->map(fn ($v) => ['id' => (int) $v->id, 'name' => $names[(int) $v->id] ?? $v->warehouse_name, 'rep' => $v->sales_rep, 'company' => (int) $v->company_id])->all();
    }

    /**
     * The warehouses this user can take goods from or put them in.
     *
     * @return list<array{id: int, name: string, company: int}>
     */
    public function warehouses(User $user): array
    {
        $names = DataTranslations::map('warehouse', 'warehouse_name');

        return DB::table('warehouses')->where(['is_group' => false, 'is_transit' => false, 'is_damaged' => false, 'is_enabled' => true])
            ->when($this->allowed($user, 'company') !== null, fn ($q) => $q->whereIn('company_id', $this->allowed($user, 'company')))
            ->when($this->allowed($user, 'warehouse') !== null, fn ($q) => $q->whereIn('id', $this->allowed($user, 'warehouse')))
            ->orderBy('id')->get(['id', 'warehouse_name', 'company_id'])
            ->map(fn ($w) => ['id' => (int) $w->id, 'name' => $names[(int) $w->id] ?? $w->warehouse_name, 'company' => (int) $w->company_id])->all();
    }

    /**
     * What each item has in a warehouse, in its stock unit.
     *
     * @param  list<array{0: int, 1: int}>  $wanted  item and warehouse
     * @return array<string, string> "item-warehouse" => quantity
     */
    public function inStock(Company $company, array $wanted): array
    {
        return $this->stock($company, $wanted);
    }

    /** What follows the values on the form, as SalesInvoiceController::prepare left them. */
    public function info(array $data, User $user, ?Document $document): array
    {
        $shared = $this->shared('sales_invoice', $data, $user, $document);
        if ($shared === []) {
            return [];
        }
        $company = Company::query()->findOrFail($data['company_id']);
        $rows = collect($data['items'] ?? [])->map(fn ($row) => (object) $row)->values();
        $submitted = $document !== null && $document->docstatus !== DocStatus::Draft;
        $rate = Decimal::is($data['conversion_rate'] ?? null) ? (string) $data['conversion_rate'] : '1';
        [$paid, $left] = SalesInvoiceController::paidNow($data);

        return array_replace($shared, [
            'terms' => self::name('payment_terms_templates', 'template_name', $data['payment_terms_template_id'] ?? null),
            'dueDate' => filled($data['due_date'] ?? null) ? Carbon::parse($data['due_date'])->toDateString() : null,
            'totals' => $shared['totals'] + ['paid' => $paid, 'left' => $left, 'leftBase' => bcadd(bcmul($left, $rate, 9), '0.0005', 3)],
            'method' => $this->usualMethod($company, $data),
            'deposit' => $this->deposit($data, $rows, $submitted),
            'schedule' => collect($data['payment_schedule'] ?? [])->map(fn ($p) => ['due_date' => Carbon::parse($p['due_date'])->toDateString(), 'amount' => self::plain((string) $p['payment_amount']),
                'outstanding' => self::plain((string) $p['outstanding'])])->values()->all(),
            'points' => $this->points($data, $rate),
            'entries' => $this->entries($company, $data, $rows, $user, $submitted ? $document : null),
        ]);
    }

    /**
     * What every sale's design shows, whichever document it is: the customer, the lines, the totals and the approval.
     *
     * @param  bool  $everywhere  stock counts in all the company's warehouses (an offer doesn't say where the goods leave from)
     * @return array<string, mixed> empty when the company isn't chosen, or isn't theirs to see
     */
    public function shared(string $docType, array $data, User $user, ?Document $document, bool $everywhere = false): array
    {
        $company = filled($data['company_id'] ?? null) ? Company::query()->find($data['company_id']) : null;
        $allowed = $this->allowed($user, 'company');
        if (! $company || ($allowed !== null && ! in_array($company->id, array_map('intval', $allowed), true))) {
            return []; // another branch's customers and stock aren't theirs to see
        }
        $rows = collect($data['items'] ?? [])->map(fn ($row) => (object) $row)->values();
        $typed = $rows->filter(fn ($row) => empty($row->is_given_free) && ! $this->fromRule($row))->values();
        $submitted = $document !== null && $document->docstatus !== DocStatus::Draft;
        $rate = Decimal::is($data['conversion_rate'] ?? null) ? (string) $data['conversion_rate'] : '1';

        return [
            'currency' => (int) ($data['currency_id'] ?? $company->default_currency_id),
            'baseCurrency' => (int) $company->default_currency_id,
            // 0 while there is none yet: the amounts typed wait for it.
            'rate' => Decimal::is($data['conversion_rate'] ?? null) ? self::plain($rate) : '0',
            'priceList' => self::name('price_lists', 'price_list_name', $data['price_list_id'] ?? null),
            'warehouse' => self::name('warehouses', 'warehouse_name', $data['set_warehouse_id'] ?? null),
            'costCenter' => self::name('cost_centers', 'cost_center_name', $data['cost_center_id'] ?? null),
            'customer' => $this->customer($company, filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null, $user),
            'rows' => $this->rows($company, $typed, $rows, $data, $everywhere),
            // Lines a promotion adds by itself.
            'free' => $rows->filter(fn ($row) => $this->fromRule($row))->map(fn ($row) => ['name' => $row->item_name ?? '', 'qty' => self::plain((string) $row->qty),
                'unit' => self::name('uoms', 'uom_name', $row->uom_id ?? null)])->values()->all(),
            'totals' => $this->totals($typed, $data) + ['base' => bcadd(bcmul((string) ($data['grand_total'] ?? '0'), $rate, 9), '0.0005', 3)],
            'referralError' => $submitted ? null : $this->referralError($data, $docType === 'sales_invoice' ? $document : null),
            'approval' => $submitted ? null : $this->approval($docType, $data, $rows, $user),
        ];
    }

    private static function name(string $table, string $column, mixed $id): ?string
    {
        return filled($id) ? DB::table($table)->where('id', $id)->value($column) : null;
    }

    /** A free line a pricing rule added (or one kept from an order), not one typed here. */
    private function fromRule(object $row): bool
    {
        return ! empty($row->is_free_item) && empty($row->is_given_free)
            && collect(array_keys(PricingRules::SOURCES))->every(fn (string $link) => blank($row->{$link} ?? null));
    }

    /** What the customer owes now, and the part of it that is late. */
    private function customer(Company $company, ?int $id, User $user): ?array
    {
        if (! $id || ! $this->permissions->canSee($user, DocType::byName('customer'), $id)) {
            return null;
        }
        $late = DB::table('payment_schedules as s')->join('sales_invoices as i', fn ($j) => $j->on('i.id', '=', 's.parent_id')->where('s.parent_type', 'sales_invoice'))
            ->where(['i.company_id' => $company->id, 'i.customer_id' => $id, 'i.docstatus' => 1])->where('s.outstanding', '>', 0)->where('s.due_date', '<', now()->toDateString())
            ->selectRaw('coalesce(sum(round(s.outstanding * i.conversion_rate, 3)), 0) as amount, min(s.due_date) as since')->first();

        return ['id' => $id, 'name' => DB::table('customers')->where('id', $id)->value('customer_name'), 'owes' => CustomerAdjustmentController::balance($company->id, $id),
            'late' => self::plain((string) $late->amount), 'lateDays' => $late->since ? (int) Carbon::parse($late->since)->startOfDay()->diffInDays(now()->startOfDay()) : 0];
    }

    /**
     * Each typed line's stock, units and what leaves stock, in the order the lines were sent.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Company $company, Collection $typed, Collection $all, array $data, bool $everywhere): array
    {
        $facts = $this->items($typed->pluck('item_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        $inStock = $everywhere ? $this->stockEverywhere($company, $typed->map(fn ($row) => (int) ($row->item_id ?? 0))->all())
            : $this->stock($company, $typed->map(fn ($row) => [(int) ($row->item_id ?? 0), (int) ($row->warehouse_id ?? 0)])->all());
        $keyOf = fn (object $row) => ($row->item_id ?? 0).'-'.($everywhere ? 0 : ($row->warehouse_id ?? 0));
        $wanted = [];
        foreach ($all as $row) {
            $key = $keyOf($row);
            $wanted[$key] = bcadd($wanted[$key] ?? '0', (string) ($row->stock_qty ?? '0') ?: '0', 6);
        }
        $warehouses = DB::table('warehouses')->whereIn('id', $typed->pluck('warehouse_id')->filter()->unique())->pluck('warehouse_name', 'id');
        $expiry = DB::table('batches')->whereIn('id', $typed->pluck('batch_id')->filter()->unique())->pluck('expiry_date', 'id');

        return $typed->map(function (object $row) use ($facts, $inStock, $wanted, $warehouses, $expiry, $data, $everywhere, $keyOf) {
            $item = $facts[(int) ($row->item_id ?? 0)] ?? null;
            if (! $item) {
                return [];
            }
            $key = $keyOf($row);
            $stock = $item['stocked'] && ($everywhere || filled($row->warehouse_id ?? null)) ? ($inStock[$key] ?? '0') : null;
            $free = Approvals::freeStockQty($row);

            return ['item' => $item, 'stock' => $stock === null ? null : self::plain($stock), 'warehouse' => $everywhere ? null : ($warehouses[$row->warehouse_id ?? 0] ?? null),
                'short' => $stock !== null && ($everywhere || ! empty($data['update_stock'])) && bccomp($wanted[$key] ?? '0', $stock, 6) > 0,
                'out' => bccomp($free, '0', 6) > 0 ? ['all' => self::plain(bcadd((string) ($row->stock_qty ?? '0') ?: '0', $free, 6)), 'free' => self::plain($free)] : null,
                'expiry' => filled($row->batch_id ?? null) && ($expiry[$row->batch_id] ?? null) ? Carbon::parse($expiry[$row->batch_id])->toDateString() : null];
        })->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> item id => its name, units, and whether it keeps stock, batches or serial numbers
     */
    public function items(array $ids): array
    {
        $units = DB::table('uoms')->pluck('uom_name', 'id');
        $others = DB::table('item_uoms')->where('parent_type', 'item')->whereIn('parent_id', $ids)->orderBy('idx')->get(['parent_id', 'uom_id', 'conversion_factor'])->groupBy('parent_id');

        return DB::table('items')->whereIn('id', $ids)->get(['id', 'item_name', 'stock_uom_id', 'is_stock_item', 'has_batch_no', 'has_serial_no'])->mapWithKeys(fn ($i) => [(int) $i->id => [
            'id' => (int) $i->id, 'name' => $i->item_name, 'unit' => $units[$i->stock_uom_id] ?? '', 'stocked' => (bool) $i->is_stock_item || Bundles::is((int) $i->id),
            'batch' => (bool) $i->has_batch_no, 'serial' => (bool) $i->has_serial_no,
            'units' => collect([['id' => (int) $i->stock_uom_id, 'name' => $units[$i->stock_uom_id] ?? '', 'factor' => '1']])->concat(($others[$i->id] ?? collect())
                ->map(fn ($u) => ['id' => (int) $u->uom_id, 'name' => $units[$u->uom_id] ?? '', 'factor' => self::plain((string) $u->conversion_factor)]))->unique('id')->values()->all(),
        ]])->all();
    }

    /**
     * What is in each of the company's warehouses; a bundle has as many as its parts make.
     *
     * @param  list<array{0: int, 1: int}>  $wanted  item and warehouse
     * @return array<string, string> "item-warehouse" => quantity in the stock unit
     */
    private function stock(Company $company, array $wanted): array
    {
        $bundles = collect($wanted)->pluck(0)->unique()->mapWithKeys(fn (int $id) => [$id => Bundles::parts($id)])->filter();
        $ids = collect($wanted)->pluck(0)->merge($bundles->flatMap(fn (array $parts) => array_keys($parts)))->unique();
        $bins = DB::table('bins')->whereIn('item_id', $ids)
            ->whereIn('warehouse_id', DB::table('warehouses')->where('company_id', $company->id)->whereIn('id', collect($wanted)->pluck(1)->unique())->pluck('id'))->get(['item_id', 'warehouse_id', 'actual_qty'])
            ->mapWithKeys(fn ($b) => [$b->item_id.'-'.$b->warehouse_id => (string) $b->actual_qty]);

        return collect($wanted)->mapWithKeys(fn (array $w) => ["{$w[0]}-{$w[1]}" => isset($bundles[$w[0]])
            ? collect($bundles[$w[0]])->map(fn (string $qty, int $part) => bccomp($qty, '0', 6) > 0 ? bcdiv($bins["{$part}-{$w[1]}"] ?? '0', $qty, 0) : '0')
                ->reduce(fn (?string $least, string $n) => $least === null || bccomp($n, $least, 6) < 0 ? $n : $least) ?? '0'
            : ($bins["{$w[0]}-{$w[1]}"] ?? '0')])->all();
    }

    /**
     * What the company has of each item in all its warehouses that sell, damaged goods left out.
     *
     * @param  list<int>  $items
     * @return array<string, string> "item-0" => quantity in the stock unit
     */
    private function stockEverywhere(Company $company, array $items): array
    {
        $warehouses = DB::table('warehouses')->where(['company_id' => $company->id, 'is_group' => false, 'is_damaged' => false, 'is_enabled' => true])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $items = array_values(array_unique($items));
        $each = $this->stock($company, collect($items)->crossJoin($warehouses)->all());

        return collect($items)->mapWithKeys(fn (int $item) => ["{$item}-0" => collect($warehouses)->reduce(fn (string $sum, int $at) => bcadd($sum, $each["{$item}-{$at}"] ?? '0', 6), '0')])->all();
    }

    /** The discounts added up: on the lines, on the whole invoice and from a referral code. */
    private function totals(Collection $typed, array $data): array
    {
        $before = '0';
        foreach ($typed as $row) {
            if (Decimal::is($row->rate ?? null)) {
                $before = bcadd($before, TaxCalculator::round(bcmul(Decimal::is($row->qty ?? null) ? (string) $row->qty : '0', self::price($row), 9)), 3);
            }
        }
        $lines = bcsub($before, (string) ($data['total'] ?? '0') ?: '0', 3);
        $whole = bcadd((string) ($data['discount_amount'] ?? '0') ?: '0', '0', 3);
        $referral = bcadd((string) ($data['referral_discount'] ?? '0') ?: '0', '0', 3);

        return ['before' => $before, 'lines' => $lines, 'whole' => $whole, 'referral' => $referral, 'discounts' => bcadd(bcadd($lines, $whole, 3), $referral, 3),
            'quantity' => self::plain($typed->reduce(fn (string $s, object $r) => bcadd($s, Decimal::is($r->qty ?? null) ? (string) $r->qty : '0', 6), '0'))];
    }

    /** The price of a line before its own discount: the list's when it has one, else the price typed. */
    private static function price(object $row): string
    {
        $off = Decimal::is($row->discount_percentage ?? null) && bccomp((string) $row->discount_percentage, '0', 9) > 0
            || Decimal::is($row->discount_amount ?? null) && bccomp((string) $row->discount_amount, '0', 3) > 0;

        return $off && Decimal::is($row->price_list_rate ?? null) ? (string) $row->price_list_rate : (string) $row->rate;
    }

    /** The deposit paid on the orders it is for: what comes off, or that it can't because the exchange rate is another. */
    private function deposit(array $data, Collection $rows, bool $submitted): ?array
    {
        $amount = (string) ($data['deposit_amount'] ?? '0') ?: '0';
        $deposits = $submitted ? ['list' => [], 'otherRate' => null] : app(Deposits::class)->forInvoice($data, $rows);

        return bccomp($amount, '0', 3) > 0 || $deposits['otherRate'] ? ['amount' => self::plain($amount), 'orders' => array_column($deposits['list'], 'order'), 'otherRate' => $deposits['otherRate']] : null;
    }

    /**
     * The first thing that is lacking, or null: in its warehouse, or in all of them where none is chosen yet.
     *
     * @param  Collection<int, object>  $wanted  item_id, item_name, warehouse_id and stock_qty, what is needed of it
     */
    public function shortOf(Company $company, Collection $wanted): ?string
    {
        $wanted = $wanted->filter(fn ($w) => bccomp((string) $w->stock_qty, '0', 6) > 0);
        [$placed, $open] = $wanted->partition(fn ($w) => filled($w->warehouse_id));
        $stock = $this->stock($company, $placed->map(fn ($w) => [(int) $w->item_id, (int) $w->warehouse_id])->values()->all())
            + $this->stockEverywhere($company, $open->map(fn ($w) => (int) $w->item_id)->values()->all());

        return $wanted->groupBy(fn ($w) => $w->item_id.'-'.(int) $w->warehouse_id)
            ->first(fn (Collection $of, string $key) => bccomp($of->reduce(fn (string $s, $w) => bcadd($s, (string) $w->stock_qty, 6), '0'), $stock[$key] ?? '0', 6) > 0)?->first()->item_name;
    }

    /** The payment method to start with in the invoice's currency: the territory's, when it has one. */
    public function usualMethod(Company $company, array $data): ?int
    {
        $territory = filled($data['territory_id'] ?? null) ? PartyAccounts::territory($company->id, (int) $data['territory_id']) : null;

        return $territory?->payment_method_id ? (int) $territory->payment_method_id : null;
    }

    private function points(array $data, string $rate): ?array
    {
        $program = app(Loyalty::class)->program(filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null);
        if (! $program) {
            return null;
        }
        $balance = (int) ($data['loyalty_balance'] ?? 0);
        $value = (string) ($data['loyalty_amount'] ?? '0') ?: '0';
        $counts = bcsub(bcmul((string) ($data['net_total'] ?? '0') ?: '0', $rate, 3), $value, 3);

        return ['balance' => $balance, 'worth' => self::plain(bcmul((string) $balance, (string) $program->point_value, 3)), 'value' => self::plain($value),
            'earns' => bccomp($counts, '0', 3) > 0 && bccomp((string) $program->amount_per_point, '0', 3) > 0 ? (int) bcdiv($counts, (string) $program->amount_per_point, 0) : 0];
    }

    private function referralError(array $data, ?Document $document): ?string
    {
        $referrals = app(Referrals::class);

        return blank($data['referral_code'] ?? null) ? null : $referrals->error((string) $data['referral_code'], $referrals->find($data['referral_code'], (int) $data['company_id']),
            Carbon::parse($data['posting_date'] ?? now())->toDateString(), $document?->getKey());
    }

    /** Why a manager must approve, and what an approval given now would be for. A manager approves their own. */
    private function approval(string $docType, array $data, Collection $rows, User $user): ?array
    {
        $approvals = app(Approvals::class);
        if ((blank($data['customer_id'] ?? null) && blank($data['new_customer_name'] ?? null)) || $rows->isEmpty() || $approvals->canApprove($user)) {
            return null;
        }
        $reasons = $approvals->needed($this->draft($data, $docType), $user, $rows);

        return $reasons ? ['reasons' => $reasons, 'key' => SalesInvoiceController::approvalKey($data)] : null;
    }

    /**
     * The entries in the books, in the company's currency: what was posted, or what submitting would post
     * with stock at today's cost. Only for those who may open the General Ledger, as it shows what goods cost.
     *
     * @return array{rows: list<array{account: string, debit: string, credit: string}>, posted: bool}|null
     */
    private function entries(Company $company, array $data, Collection $rows, User $user, ?Document $posted): ?array
    {
        if (! self::seesBooks($user)) {
            return null;
        }
        if ($posted) {
            return self::posted('sales_invoice', (int) $posted->getKey());
        }
        if (bccomp((string) ($data['grand_total'] ?? '0') ?: '0', '0', 3) <= 0 && $rows->isEmpty()) {
            return ['rows' => [], 'posted' => false];
        }

        $invoice = $this->draft($data);
        $controller = DocType::byName('sales_invoice')->controllerInstance();
        [$lines] = $controller->saleLines($invoice, $company, $rows->filter(fn ($row) => filled($row->item_id ?? null)), collect($data['taxes'] ?? [])->map(fn ($tax) => (object) ($tax + ['description' => null])));

        // What is paid now, or with points, is never owed.
        $receivable = (int) ($invoice->receivable_account_id ?: $company->default_receivable_account_id);
        $base = fn (string $amount) => TaxCalculator::round(bcmul($amount, (string) $invoice->conversion_rate, 9));
        [$paid] = SalesInvoiceController::paidNow($data);
        $points = app(Loyalty::class)->program((int) ($data['customer_id'] ?? 0));
        foreach ([[filled($data['paid_now_method_id'] ?? null) ? DB::table('payment_methods')->where('id', $data['paid_now_method_id'])->value('account_id') : null, $base($paid)],
            [$points?->expense_account_id, (string) ($data['loyalty_amount'] ?? '0') ?: '0']] as [$account, $amount]) {
            if ($account && bccomp($amount, '0', 3) > 0) {
                array_unshift($lines, ['account_id' => (int) $account, 'debit' => $amount, 'credit' => '0']);
                $lines[] = ['account_id' => $receivable, 'debit' => '0', 'credit' => $amount];
            }
        }

        return ['rows' => self::byAccount([...$lines, ...(empty($data['update_stock']) ? [] : $this->costLines($company, $rows))]), 'posted' => false];
    }

    /** Entries show what goods cost, so they are for those who may open the General Ledger. */
    public static function seesBooks(User $user): bool
    {
        $ledger = ReportRegistry::find('general-ledger');

        return $ledger && ReportRegistry::canOpen($user, $ledger);
    }

    /** @return array{rows: list<array{account: string, debit: string, credit: string}>, posted: bool} what a document posted */
    public static function posted(string $type, int $id): array
    {
        return ['rows' => self::byAccount(DB::table('gl_entries')->where(['voucher_type' => $type, 'voucher_id' => $id, 'is_cancelled' => false])->orderBy('id')->get(['account_id', 'debit', 'credit'])
            ->map(fn ($l) => (array) $l)->all()), 'posted' => true];
    }

    /** What the goods cost, at their cost in stock today (StockOut posts it exactly on submit). */
    public function costLines(Company $company, Collection $rows): array
    {
        $moves = $rows->filter(fn ($row) => filled($row->item_id ?? null) && filled($row->warehouse_id ?? null))->flatMap(function (object $row) {
            $parts = Bundles::parts((int) $row->item_id);

            return $parts === null ? [[(int) $row->item_id, (string) ($row->stock_qty ?? '0') ?: '0', $row]]
                : collect($parts)->map(fn (string $qty, int $item) => [$item, bcmul((string) $row->stock_qty, $qty, 6), $row])->values()->all();
        });
        $costs = DB::table('bins')->whereIn('item_id', $moves->pluck(0)->unique())->get(['item_id', 'warehouse_id', 'valuation_rate'])->mapWithKeys(fn ($b) => [$b->item_id.'-'.$b->warehouse_id => (string) $b->valuation_rate]);

        return $moves->flatMap(function (array $move) use ($company, $costs) {
            [$item, $qty, $row] = $move;
            $cost = TaxCalculator::round(bcmul($qty, $costs[$item.'-'.$row->warehouse_id] ?? '0', 9));

            return [['account_id' => (int) (($row->expense_account_id ?? null) ?: $company->default_cogs_account_id), 'debit' => $cost, 'credit' => '0'],
                ['account_id' => (int) StockAccounts::of($company, (int) $row->warehouse_id), 'debit' => '0', 'credit' => $cost]];
        })->all();
    }

    /** One line per account, each on the side it ends on. */
    public static function byAccount(array $lines): array
    {
        $net = [];
        foreach ($lines as $line) {
            $net[(int) $line['account_id']] = bcadd($net[(int) $line['account_id']] ?? '0', bcsub((string) $line['debit'], (string) $line['credit'], 3), 3);
        }
        $accounts = Account::query()->whereIn('id', array_keys($net))->get()->keyBy('id');

        return collect($net)->reject(fn (string $v) => bccomp($v, '0', 3) === 0)->map(fn (string $v, int $id) => ['account' => isset($accounts[$id]) ? $accounts[$id]->label() : __('Account not chosen yet'),
            'debit' => bccomp($v, '0', 3) > 0 ? self::plain($v) : '', 'credit' => bccomp($v, '0', 3) < 0 ? self::plain(ltrim($v, '-')) : ''])->values()->all();
    }

    /** The values as the document they make, for the rules that read one. It is never saved. */
    private function draft(array $data, string $type = 'sales_invoice'): Document
    {
        $docType = DocType::byName($type);

        return Document::for($docType)->forceFill(collect($data)->only($docType->dataFields()->pluck('fieldname'))->except('approval_pin')->all());
    }

    /**
     * Items for the search box: by name, code or exact barcode, with what is in stock and the price on this invoice.
     *
     * @param  array<string, mixed>  $context  company_id, set_warehouse_id, price_list_id, currency_id, conversion_rate, posting_date, customer_id
     * @param  bool  $everywhere  stock counts in all the company's warehouses, as in shared()
     * @return list<array<string, mixed>>
     */
    public function find(string $search, array $context, User $user, bool $everywhere = false): array
    {
        $search = trim($search);
        if ($search === '') {
            return [];
        }
        $company = Company::query()->find($context['company_id'] ?? 0);
        $filters = ['has_variants' => false, 'is_enabled' => true];
        $barcode = DB::table('item_barcodes')->where(['parent_type' => 'item', 'barcode' => $search])->first(['parent_id', 'uom_id']);
        $ids = array_slice(array_keys($this->links->search('item', $search, $filters)), 0, self::FOUND);
        $scanned = $barcode && in_array((int) $barcode->parent_id, $ids, true) ? (int) $barcode->parent_id : null;
        if (! $ids || ! $company || (($allowed = $this->allowed($user, 'company')) !== null && ! in_array($company->id, array_map('intval', $allowed), true))) {
            return [];
        }
        $facts = $this->items($ids);
        $customer = filled($context['customer_id'] ?? null) ? DB::table('customers')->find((int) $context['customer_id']) : null;
        $list = DB::table('price_lists')->find((int) (($context['price_list_id'] ?? null) ?: ($customer?->default_price_list_id ?: PriceLookup::mainList())));
        $date = strtotime((string) ($context['posting_date'] ?? '')) ? Carbon::parse($context['posting_date'])->toDateString() : now()->toDateString();
        $currency = (int) (($context['currency_id'] ?? null) ?: ($list?->currency_id ?? $company->default_currency_id));
        $change = $this->change($company, (int) ($list?->currency_id ?? $currency), $currency, $date);
        $territory = $customer?->territory_id ? PartyAccounts::territory($company->id, (int) $customer->territory_id) : null;
        $warehouse = (int) (($context['set_warehouse_id'] ?? null) ?: ($territory?->warehouse_id ?? 0));
        $defaults = $warehouse ? collect() : DB::table('item_defaults')->where(['parent_type' => 'item', 'company_id' => $company->id])->whereIn('parent_id', $ids)->pluck('default_warehouse_id', 'parent_id');
        $at = fn (int $id) => $warehouse ?: (int) ($defaults[$id] ?? 0);
        $ids = array_map('intval', $ids);
        $stock = $everywhere ? $this->stockEverywhere($company, $ids) : $this->stock($company, array_map(fn (int $id) => [$id, $at($id)], $ids));

        return array_map(function (int $id) use ($facts, $barcode, $scanned, $list, $date, $change, $stock, $at, $everywhere) {
            $uom = $scanned === $id && $barcode->uom_id ? (int) $barcode->uom_id : $facts[$id]['units'][0]['id'];
            $price = $list && $change ? $this->prices->rate($id, (int) $list->id, $uom, $date) : null;

            return $facts[$id] + ['uom' => $uom, 'scanned' => $scanned === $id, 'price' => $price ? self::plain(TaxCalculator::round(bcmul($price['rate'], $change, 9))) : null,
                'inStock' => $facts[$id]['stocked'] && ($everywhere || $at($id)) ? self::plain($stock[$everywhere ? "{$id}-0" : "{$id}-{$at($id)}"] ?? '0') : null];
        }, $ids);
    }

    private function change(Company $company, int $from, int $to, string $date): ?string
    {
        try {
            return app(ExchangeRates::class)->rate($company->id, $from, $to, $date)['rate'];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<int>|null */
    private function allowed(User $user, string $docType): ?array
    {
        return $this->permissions->allowedIds($user, DocType::byName($docType));
    }

    public static function plain(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** "My sales invoice form": what each switch shows, and what it can start as. */
    public static function options(): array
    {
        $vans = DB::table('warehouses')->where(['is_van' => true, 'is_enabled' => true])->exists();

        return [
            ['title' => __('Items and discounts'), 'options' => [
                ['key' => 'free', 'label' => __('Free quantity'), 'fields' => ['items.free_qty', 'items.free_uom_id'], 'simple' => true],
                ['key' => 'line_discount', 'label' => __('Discount in each row'), 'help' => __('Percent and amount'), 'fields' => ['items.discount_percentage', 'items.discount_amount'], 'simple' => true],
                ['key' => 'discount', 'label' => __('Discount on the whole invoice'), 'fields' => ['additional_discount_percentage', 'discount_amount'], 'simple' => true],
                ['key' => 'referral', 'label' => __('Referral code'), 'help' => __('Gives the discount by itself'), 'fields' => ['referral_code']],
            ]],
            ['title' => __('Payment'), 'options' => [
                ['key' => 'method', 'label' => __('Payment method'), 'help' => __('With a method chosen here, new invoices start as paid now.'), 'fields' => ['paid_now_method_id'], 'start' => 'paid_now_method_id', 'always' => true, 'simple' => true],
                ['key' => 'rest', 'label' => __('When the rest is due'), 'help' => __('Shown only when they don\'t pay all of it'), 'fields' => ['pay_rest'], 'start' => 'pay_rest', 'always' => true, 'simple' => true],
                ['key' => 'monthly', 'label' => __('Equal monthly payments'), 'help' => __('Fills in the amounts and dates'), 'fields' => ['instalment_count', 'instalment_start']],
                ['key' => 'email', 'label' => __('Email before each payment'), 'fields' => ['remind_customer']],
                ['key' => 'points', 'label' => __('Loyalty points'), 'help' => __('Shown only when the customer has points'), 'fields' => ['redeem_points']],
            ]],
            ['title' => __('More options'), 'options' => [
                ['key' => 'warehouse', 'label' => __('Warehouse'), 'fields' => ['set_warehouse_id'], 'start' => 'set_warehouse_id', 'simple' => true],
                ...($vans ? [['key' => 'van', 'label' => __('Who delivers?'), 'fields' => ['delivery_van_id'], 'start' => 'delivery_van_id']] : []),
                ['key' => 'price_list', 'label' => __('Price list'), 'fields' => ['price_list_id'], 'start' => 'price_list_id', 'simple' => true],
                ['key' => 'sales_person', 'label' => __('Sales person'), 'fields' => ['sales_person_id'], 'start' => 'sales_person_id', 'simple' => true],
                ['key' => 'commission', 'label' => __('Commission'), 'help' => __('Shows after you choose a sales person'), 'fields' => ['commission_rate']],
                ['key' => 'territory', 'label' => __('Territory'), 'help' => __('Comes from the customer'), 'fields' => ['territory_id']],
                ['key' => 'note', 'label' => __('Note on the invoice'), 'fields' => ['remarks'], 'simple' => true],
            ]],
            ['title' => __('Accounting details'), 'options' => [
                ['key' => 'accounts', 'label' => __('Accounts and cost center'), 'help' => __('Stays closed until you open it'), 'fields' => ['cost_center_id', 'free_goods_account_id'], 'simple' => true],
            ]],
        ];
    }
}

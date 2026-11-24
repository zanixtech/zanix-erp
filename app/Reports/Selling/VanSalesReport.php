<?php

namespace App\Reports\Selling;

use App\Inventory\Controllers\WarehouseController;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Printing\Money;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A sales van's day (spec §6.3): stock loaded, sold, returned and left, what it sold and the cash it collected. */
class VanSalesReport extends AccountingReport
{
    public static function key(): string
    {
        return 'van-sales';
    }

    public function label(): string
    {
        return __('Van Sales');
    }

    public function description(): string
    {
        return __('A sales van\'s day: stock loaded, sold, returned and left, its sales and the cash it collected.');
    }

    public function docType(): string
    {
        return 'warehouse';
    }

    public function filters(User $user): array
    {
        return [
            $this->companyField($user),
            Select::make('warehouse_id')->label(__('Van'))->required()->live()->options(fn (Get $get) => $this->vans($user, $get('company_id') ? (int) $get('company_id') : null)),
            DatePicker::make('date')->label(__('Day'))->required()->live(onBlur: true),
        ];
    }

    public function defaults(User $user): array
    {
        $company = $this->baseDefaults($user)['company_id'];

        return ['company_id' => $company, 'warehouse_id' => array_key_first($this->vans($user, $company)), 'date' => now()->toDateString()];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $van = DB::table('warehouses')->where(['company_id' => $company->id, 'is_van' => true])->find($filters['warehouse_id'] ?? null);
        if (! $van || ! array_key_exists($van->id, $this->vans($user, $company->id))) {
            throw ValidationException::withMessages(['warehouse_id' => __('Choose a sales van of this company.')]);
        }
        $day = Carbon::parse($filters['date'] ?? now())->toDateString();

        $moves = DB::table('stock_ledger_entries')->where(['warehouse_id' => $van->id, 'is_cancelled' => false]);
        $opening = (clone $moves)->where('posting_date', '<', $day)->groupBy('item_id')->selectRaw('item_id, sum(actual_qty) as qty')->pluck('qty', 'item_id');
        $today = (clone $moves)->where('posting_date', $day)->get(['item_id', 'voucher_type', 'actual_qty']);
        $itemIds = $opening->keys()->merge($today->pluck('item_id'))->unique();
        $items = DB::table('items')->whereIn('id', $itemIds)->orderBy('name')->get(['id', 'name', 'item_name']);

        $rows = [];
        foreach ($items as $item) {
            $mine = $today->where('item_id', $item->id);
            $sum = fn (callable $filter) => $mine->filter($filter)->reduce(fn (string $s, $m) => bcadd($s, (string) $m->actual_qty, 6), '0');
            $loaded = $sum(fn ($m) => $m->voucher_type === 'stock_entry' && $m->actual_qty > 0);
            $unloaded = bcmul($sum(fn ($m) => $m->voucher_type === 'stock_entry' && $m->actual_qty < 0), '-1', 6);
            $sold = bcmul($sum(fn ($m) => in_array($m->voucher_type, ['sales_invoice', 'delivery_note'], true)), '-1', 6);
            $returned = $sum(fn ($m) => $m->voucher_type === 'sales_return');
            $other = $sum(fn ($m) => ! in_array($m->voucher_type, ['stock_entry', 'sales_invoice', 'delivery_note', 'sales_return'], true));
            $start = bcadd((string) ($opening[$item->id] ?? '0'), '0', 6);
            $end = bcadd($start, $sum(fn () => true), 6);
            if (bccomp($start, '0', 6) === 0 && bccomp($end, '0', 6) === 0 && $mine->isEmpty()) {
                continue;
            }
            $rows[] = ['item' => $item->name.' · '.$item->item_name] + array_map(fn ($q) => self::qty($q), [
                'opening' => $start, 'loaded' => $loaded, 'sold' => $sold, 'returned' => $returned, 'unloaded' => $unloaded, 'other' => $other, 'closing' => $end,
            ]);
        }

        $sales = DB::table('sales_invoice_items as l')->join('sales_invoices as i', fn ($j) => $j->on('i.id', '=', 'l.parent_id')->where('l.parent_type', 'sales_invoice'))
            ->where(['i.docstatus' => 1, 'i.posting_date' => $day, 'l.warehouse_id' => $van->id])->sum(DB::raw('l.net_amount * i.conversion_rate'));
        $collected = $van->van_payment_method_id ? DB::table('payment_entry_lines as l')->join('payment_entries as p', fn ($j) => $j->on('p.id', '=', 'l.parent_id')->where('l.parent_type', 'payment_entry'))
            ->where(['p.docstatus' => 1, 'p.posting_date' => $day, 'l.payment_method_id' => $van->van_payment_method_id, 'p.payment_type' => 'Receive'])->sum('l.base_amount') : 0;
        $money = fn ($v) => Money::exact((string) $v, self::decimals($company));

        return new ReportResult(
            columns: [
                ['key' => 'item', 'label' => __('Item')],
                ['key' => 'opening', 'label' => __('Opening')],
                ['key' => 'loaded', 'label' => __('Loaded')],
                ['key' => 'sold', 'label' => __('Sold')],
                ['key' => 'returned', 'label' => __('Returned by Customers')],
                ['key' => 'unloaded', 'label' => __('Unloaded')],
                ['key' => 'other', 'label' => __('Adjusted')],
                ['key' => 'closing', 'label' => __('Closing')],
            ],
            rows: $rows,
            decimals: self::decimals($company),
            notes: [
                __('Sales from the van: :amount (net, before taxes).', ['amount' => $money($sales)]),
                __('Cash collected: :amount. Cash the van holds now: :held.', ['amount' => $money($collected),
                    'held' => $van->van_payment_method_id ? $money(WarehouseController::cashHeld($van)) : __('no cash method set')]),
            ],
            subtitle: $company->name.' · '.$van->warehouse_name.($van->sales_rep ? ' ('.$van->sales_rep.')' : '').' · '.$day,
        );
    }

    /** @return array<int, string> the company's vans the user may see */
    private function vans(User $user, ?int $companyId): array
    {
        $allowed = app(Permissions::class)->allowedIds($user, DocType::named('warehouse'));

        return $companyId ? DB::table('warehouses')->where(['company_id' => $companyId, 'is_van' => true])
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->orderBy('warehouse_name')->pluck('warehouse_name', 'id')->all() : [];
    }

    private static function qty(string $qty): string
    {
        return rtrim(rtrim(bcadd($qty, '0', 6), '0'), '.') ?: '0';
    }
}

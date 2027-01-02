<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Forms\Input;
use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** The sales order list in its own design (Aga, 2027-01-02): what still has to leave, what is late, and how far each order is. */
final class SalesOrderList extends DesignedList
{
    public const TABS = ['all', 'drafts', 'to_deliver', 'late', 'to_invoice', 'done', 'closed'];

    protected const OWN = ['delivery_date', 'grand_total', 'progress', 'status'];

    protected const MORE = ['territory_id', 'sales_person_id', 'set_warehouse_id', 'closed_reason'];

    protected const PLACED = ['customer_id', 'posting_date', 'deliver_in', 'per_delivered', 'per_billed'];

    /** An order wanted within so many days says how many are left. */
    private const SOON = 3;

    private const OPEN = "sales_orders.docstatus = 1 and sales_orders.status in ('To Deliver and Bill', 'To Deliver')";

    /** An order's goods: what keeps stock, and sets of such things. */
    private const GOODS = '(i.is_stock_item or exists (select 1 from product_bundles b where b.item_id = i.id and b.is_enabled))';

    private readonly string $today;

    /** @var array<int, bool> */
    private readonly array $deliversWithNotes;

    public function __construct(DocType $docType, User $user)
    {
        parent::__construct($docType, $user);
        $this->today = now()->toDateString();
        $this->deliversWithNotes = Company::query()->pluck('uses_delivery_notes', 'id')->map(fn ($v) => (bool) $v)->all();
    }

    /** @return list<Input> */
    public function filters(array $given): array
    {
        // The "Closed" tab and the column say why; a link made with it still works, and shows that it filters.
        return array_values(array_filter(parent::filters($given), fn (Input $i) => $i->name !== 'closed_reason' || filled($given[$i->name] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function page(string $tab, ?string $search, array $filters, ?string $sort, string $direction, int $page, int $perPage): array
    {
        $found = $this->found($search, $filters);
        $counts = $this->counts($found);
        $query = $this->only($found, $tab);
        $perPage = in_array($perPage, DocumentList::PAGE_SIZES, true) ? $perPage : DocumentList::PAGE_SIZES[0];
        $paginator = $this->list->sorted($this->detailed($query), $sort, $direction)->paginate($perPage, ['*'], 'page', max(1, $page), $counts[$tab]);
        $shown = $this->shown();
        $extras = $this->extras->only($shown)->keys()->all();
        $write = app(Permissions::class)->can($this->user, $this->docType, PermissionType::Write);

        return [
            'tabs' => $counts,
            // Whether there is any order at all: a company's first one gets a page that says how.
            'any' => $counts['all'] > 0 || $this->list->matching(null, [])->exists(),
            'sum' => $this->sum($query, 'sales_orders.grand_total * '.self::share('(r.qty - least(r.delivered_qty, r.qty)) / nullif(r.qty, 0)', 'r.net_amount', self::GOODS), self::OPEN),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => $this->columns($extras),
            'rows' => collect($paginator->items())->map(fn (Document $o) => $this->row($o, $extras, $write))->all(),
            'total' => $counts[$tab], 'page' => $paginator->currentPage(), 'perPage' => $perPage, 'lastPage' => $paginator->lastPage(),
        ];
    }

    public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult
    {
        $shown = $this->shown();
        $extras = $this->extras->only($shown);
        $has = fn (string $key) => in_array($key, $shown, true);
        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => __('Order')], ['key' => 'date', 'label' => __('Date')], ['key' => 'customer', 'label' => __('Customer')],
            $has('delivery_date') ? ['key' => 'until', 'label' => self::label('delivery_date')] : null,
            $has('grand_total') ? ['key' => 'currency', 'label' => __('Currency')] : null,
            $has('grand_total') ? ['key' => 'total', 'label' => __('Total')] : null,
            $has('progress') ? ['key' => 'delivered', 'label' => __('Delivered (%)')] : null,
            $has('progress') ? ['key' => 'invoiced', 'label' => __('Invoiced (%)')] : null,
            $has('status') ? ['key' => 'status', 'label' => __('Status')] : null,
            ...$extras->map(fn (DocField $f) => ['key' => 'x_'.$f->fieldname, 'label' => $f->displayLabel()])->values(),
        ]));
        $rows = [];
        foreach ($this->list->sorted($this->detailed($this->only($this->found($search, $filters), $tab)), $sort, $direction)->cursor() as $order) {
            $row = ['name' => $order->name, 'date' => Carbon::parse($order->posting_date)->toDateString(), 'customer' => $this->list->value($order, 'customer_id'),
                'until' => $this->until($order), 'currency' => $order->currency_code, 'total' => (string) $order->grand_total,
                'delivered' => self::percent($order, 'delivered'), 'invoiced' => self::percent($order, 'billed'), 'status' => self::statusLabel(SalesOrderScreen::state($order))];
            foreach ($extras->keys() as $key) {
                $value = $this->list->value($order, $key);
                $row['x_'.$key] = is_bool($value) ? ($value ? __('Yes') : __('No')) : $value;
            }
            $rows[] = $row;
        }

        return new ReportResult($columns, $rows);
    }

    /** @return array{0: string, 1: list<string>} */
    protected function condition(string $tab): array
    {
        return match ($tab) {
            'drafts' => ['sales_orders.docstatus = 0', []],
            'to_deliver' => [self::OPEN, []],
            'late' => [self::OPEN.' and sales_orders.delivery_date < ?', [$this->today]],
            'to_invoice' => ["sales_orders.docstatus = 1 and sales_orders.status = 'To Bill'", []],
            'done' => ["sales_orders.docstatus = 1 and sales_orders.status = 'Completed'", []],
            'closed' => ["sales_orders.docstatus = 1 and sales_orders.status = 'Closed'", []],
            default => ['true', []],
        };
    }

    /** By value, as on the order itself (OrderProgress). */
    private function detailed(Builder $query): Builder
    {
        return $this->withCurrency($query)
            ->selectRaw(self::share('least(r.delivered_qty / nullif(r.qty, 0), 1)', 'case when '.self::GOODS.' then r.net_amount end', self::GOODS).' as delivered_share')
            ->selectRaw(self::share('least(r.billed_qty / nullif(r.qty, 0), 1)', 'r.net_amount', 'true').' as billed_share');
    }

    /** The part of an order's value its lines make: each line's own part, out of the value in $of. */
    private static function share(string $part, string $of, string $lines): string
    {
        return "coalesce((select sum(case when {$lines} then r.net_amount * ({$part}) else 0 end) / nullif(sum({$of}), 0) from sales_order_items r join items i on i.id = r.item_id where r.parent_type = 'sales_order' and r.parent_id = sales_orders.id), 0)";
    }

    private static function percent(Document $order, string $what): int
    {
        return OrderProgress::percent(bcadd((string) $order->{$what.'_share'}, '0', 12), bccomp((string) $order->{'per_'.$what}, '100', 3) >= 0);
    }

    private function until(Document $order): ?string
    {
        return $order->delivery_date ? Carbon::parse($order->delivery_date)->toDateString() : null;
    }

    /** @param  list<string>  $extras */
    private function row(Document $order, array $extras, bool $write): array
    {
        $url = "/next/d/sales_order/{$order->getKey()}";
        $status = SalesOrderScreen::state($order);
        $until = $this->until($order);
        $days = in_array($status, ['to_deliver', 'part'], true) && $until !== null ? (int) Carbon::parse($this->today)->diffInDays(Carbon::parse($until)) : null;
        // Without delivery notes the invoice delivers.
        $deliver = ($this->deliversWithNotes[(int) $order->company_id] ?? false) ? 'deliver' : 'invoice';
        $step = ['draft' => 'continue', 'to_deliver' => $deliver, 'part' => $deliver, 'to_invoice' => 'invoice'][$status] ?? null;

        return ['id' => (int) $order->getKey(), 'url' => $url, 'name' => $order->name, 'date' => Carbon::parse($order->posting_date)->toDateString(),
            'customer' => $this->list->value($order, 'customer_id'), 'until' => $until, 'daysLeft' => $days !== null && $days <= self::SOON ? $days : null,
            'total' => $order->currency_code.' '.Money::exact((string) $order->grand_total, (int) $order->currency_digits),
            'delivered' => self::percent($order, 'delivered'), 'invoiced' => self::percent($order, 'billed'),
            'status' => $status, 'action' => $step && $write ? ['name' => $step, 'url' => $url] : null,
            'cells' => array_map(fn (string $key) => $this->list->value($order, $key), $extras)];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => __('Draft'), 'to_deliver' => __('To deliver'), 'part' => __('Part delivered'), 'to_invoice' => __('To invoice'),
            'done' => __('Done'), 'closed' => __('Closed'), default => __('Cancelled'),
        };
    }

    protected static function label(string $column): string
    {
        return match ($column) {
            'delivery_date' => __('Deliver by'), 'grand_total' => __('Total'), 'progress' => __('Progress'), default => __('Status'),
        };
    }
}

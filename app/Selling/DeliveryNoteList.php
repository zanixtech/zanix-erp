<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Forms\Input;
use App\Metadata\DataTranslations;
use App\Models\DocField;
use App\Models\Document;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Reports\ReportResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The delivery note list in its own design (Aga, 2027-01-02): what is on the way, what waits for its invoice, and who delivers. */
final class DeliveryNoteList extends DesignedList
{
    public const TABS = ['all', 'drafts', 'on_way', 'to_invoice', 'invoiced', 'cancelled'];

    protected const OWN = ['sales_order_id', 'grand_total', 'delivery_van_id', 'status'];

    protected const MORE = ['territory_id', 'set_warehouse_id', 'received_by', 'received_on'];

    protected const PLACED = ['customer_id', 'posting_date', 'per_billed'];

    /** "Who delivers": the customer collects. */
    private const COLLECTS = 'none';

    private const LINES = "from delivery_note_items r left join sales_order_items o on o.id = r.so_detail_id where r.parent_type = 'delivery_note' and r.parent_id = delivery_notes.id";

    private const KEPT = '(r.qty - r.came_back_qty)';

    /** As SellingChain::toInvoice. */
    private const TO_INVOICE = '(greatest(least(r.qty - r.came_back_qty - r.billed_qty, coalesce(o.delivered_qty - o.billed_qty, r.qty)), 0))';

    /** @return list<Input> */
    public function filters(array $given): array
    {
        $inputs = parent::filters($given);
        $vans = $this->vans();
        // After the dates, as in the design.
        array_splice($inputs, 2, 0, $vans ? [Input::select('van', __('Who delivers'), [self::COLLECTS => __('Customer collects')] + $vans)] : []);

        return $inputs;
    }

    /** @return array<int, string> the vans there are, with their drivers */
    private function vans(): array
    {
        $names = DataTranslations::map('warehouse', 'warehouse_name');

        return DB::table('warehouses as w')->where('w.is_group', false)->where(fn ($q) => $q->where(['w.is_van' => true, 'w.is_enabled' => true])
            ->orWhereExists(fn ($n) => $n->from('delivery_notes')->whereColumn('delivery_notes.delivery_van_id', 'w.id')))
            ->orderBy('w.warehouse_name')->get(['w.id', 'w.warehouse_name', 'w.sales_rep'])->mapWithKeys(fn ($w) => [(int) $w->id => DeliveryVan::label($names[(int) $w->id] ?? $w->warehouse_name, $w->sales_rep)])->all();
    }

    protected function found(?string $search, array $filters): Builder
    {
        $van = $filters['van'] ?? null;

        return parent::found($search, array_diff_key($filters, ['van' => true]))
            ->when($van === self::COLLECTS, fn ($q) => $q->whereNull('delivery_notes.delivery_van_id'))
            ->when(filled($van) && $van !== self::COLLECTS, fn ($q) => $q->where('delivery_notes.delivery_van_id', (int) $van));
    }

    /** Also by the order it is for. */
    protected function alsoFinds(Builder $query, string $like): Builder
    {
        return $query->orWhereIn('delivery_notes.sales_order_id', DB::table('sales_orders')->select('id')->where('name', 'ilike', $like));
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
        $paginator = $this->ordered($query, $sort, $direction)->paginate($perPage, ['*'], 'page', max(1, $page), $counts[$tab]);
        $shown = $this->shown();
        $extras = $this->extras->only($shown)->keys()->all();
        $write = app(Permissions::class)->can($this->user, $this->docType, PermissionType::Write);
        $vans = $this->vans();

        return [
            'tabs' => $counts,
            // Whether there is any delivery at all: a company's first one gets a page that says how.
            'any' => $counts['all'] > 0 || $this->list->matching(null, [])->exists(),
            'sum' => $this->sum($query, 'delivery_notes.grand_total * '.self::share(self::TO_INVOICE), $this->condition('to_invoice')[0]),
            'own' => array_values(array_intersect(self::OWN, $shown)),
            'columns' => $this->columns($extras),
            'rows' => collect($paginator->items())->map(fn (Document $n) => $this->row($n, $extras, $write, $vans))->all(),
            'total' => $counts[$tab], 'page' => $paginator->currentPage(), 'perPage' => $perPage, 'lastPage' => $paginator->lastPage(),
        ];
    }

    public function export(string $tab, ?string $search, array $filters, ?string $sort, string $direction): ReportResult
    {
        $shown = $this->shown();
        $extras = $this->extras->only($shown);
        $has = fn (string $key) => in_array($key, $shown, true);
        $vans = $this->vans();
        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => __('Delivery')], ['key' => 'date', 'label' => __('Date')], ['key' => 'customer', 'label' => __('Customer')],
            $has('sales_order_id') ? ['key' => 'order', 'label' => self::label('sales_order_id')] : null,
            $has('grand_total') ? ['key' => 'currency', 'label' => __('Currency')] : null,
            $has('grand_total') ? ['key' => 'total', 'label' => __('Total')] : null,
            $has('delivery_van_id') ? ['key' => 'van', 'label' => self::label('delivery_van_id')] : null,
            $has('status') ? ['key' => 'status', 'label' => __('Status')] : null,
            ...$extras->map(fn (DocField $f) => ['key' => 'x_'.$f->fieldname, 'label' => $f->displayLabel()])->values(),
        ]));
        $rows = [];
        foreach ($this->ordered($this->only($this->found($search, $filters), $tab), $sort, $direction)->cursor() as $note) {
            $row = ['name' => $note->name, 'date' => Carbon::parse($note->posting_date)->toDateString(), 'customer' => $this->list->value($note, 'customer_id'), 'order' => $note->order_name,
                'currency' => $note->currency_code, 'total' => self::total($note), 'van' => $vans[(int) $note->delivery_van_id] ?? __('Customer collects'), 'status' => DeliveryNoteScreen::stateLabel(DeliveryNoteScreen::state($note))];
            foreach ($extras->keys() as $key) {
                $value = $this->list->value($note, $key);
                $row['x_'.$key] = is_bool($value) ? ($value ? __('Yes') : __('No')) : $value;
            }
            $rows[] = $row;
        }

        return new ReportResult($columns, $rows);
    }

    /** @return array{0: string, 1: list<string>} as DeliveryNoteScreen::state */
    protected function condition(string $tab): array
    {
        $waits = "delivery_notes.docstatus = 1 and delivery_notes.status <> 'Completed' and delivery_notes.received_on";

        return match ($tab) {
            'drafts' => ['delivery_notes.docstatus = 0', []],
            'on_way' => [$waits.' is null', []],
            'to_invoice' => [$waits.' is not null', []],
            'invoiced' => ["delivery_notes.docstatus = 1 and delivery_notes.status = 'Completed'", []],
            'cancelled' => ['delivery_notes.docstatus = 2', []],
            default => ['true', []],
        };
    }

    /** By total, it is the total shown: of what the customer took. */
    private function ordered(Builder $query, ?string $sort, string $direction): Builder
    {
        $sorted = $this->list->sorted($this->detailed($query), $sort, $direction);

        return $sort !== 'grand_total' ? $sorted : $sorted->reorder()
            ->orderByRaw('delivery_notes.grand_total * '.self::share(self::KEPT).($direction === 'desc' ? ' desc' : ' asc'))->orderByDesc('delivery_notes.id');
    }

    private function detailed(Builder $query): Builder
    {
        return $this->withCurrency($query)->selectRaw(self::share(self::KEPT).' as kept_share')
            ->selectRaw('(select name from sales_orders where sales_orders.id = delivery_notes.sales_order_id) as order_name');
    }

    /** The part of a note's value that a part of each line's quantity makes. */
    private static function share(string $quantity): string
    {
        return "coalesce((select sum(r.net_amount * {$quantity} / nullif(r.qty, 0)) / nullif(sum(r.net_amount), 0) ".self::LINES.'), 1)';
    }

    /** What the customer took. */
    private static function total(Document $note): string
    {
        return bcadd(bcmul((string) $note->grand_total, bcadd((string) $note->kept_share, '0', 15), 9), '0.0005', 3);
    }

    /**
     * @param  list<string>  $extras
     * @param  array<int, string>  $vans
     */
    private function row(Document $note, array $extras, bool $write, array $vans): array
    {
        $url = "/next/d/delivery_note/{$note->getKey()}";
        $status = DeliveryNoteScreen::state($note);
        $step = ['draft' => 'continue', 'on_way' => 'confirm', 'to_collect' => 'confirm', 'to_invoice' => 'invoice'][$status] ?? null;

        return ['id' => (int) $note->getKey(), 'url' => $url, 'name' => $note->name, 'date' => Carbon::parse($note->posting_date)->toDateString(), 'customer' => $this->list->value($note, 'customer_id'),
            'order' => $note->order_name, 'total' => $note->currency_code.' '.Money::exact(self::total($note), (int) $note->currency_digits),
            'van' => $note->delivery_van_id ? ($vans[(int) $note->delivery_van_id] ?? null) : null, 'status' => $status,
            'action' => match (true) {
                $step !== null => $write ? ['name' => $step, 'url' => $url] : null,
                $status === 'invoiced' => ['name' => 'print', 'url' => route('zanix.print', ['doctype' => 'delivery_note', 'id' => $note->getKey()], false)],
                default => null,
            },
            'cells' => array_map(fn (string $key) => $this->list->value($note, $key), $extras)];
    }

    protected static function label(string $column): string
    {
        return match ($column) {
            'sales_order_id' => __('For order'), 'grand_total' => __('Total'), 'delivery_van_id' => __('Who delivers'), default => __('Status'),
        };
    }
}

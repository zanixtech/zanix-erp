<?php

namespace App\Selling;

use App\Documents\DocumentList;
use App\Inventory\BatchSerial;
use App\Metadata\DocStatus;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the delivery note's own form design shows beside the document's fields (Aga, 2027-01-02): the order and what is
 * left of it, each item's stock, and once submitted where the goods are, who received them and the next step. It reads
 * only; every rule stays in DeliveryNoteController and DeliveryReceipt.
 */
final class DeliveryNoteScreen
{
    private const FOUND = 8;

    public function __construct(private readonly Permissions $permissions, private readonly SalesInvoiceScreen $sales) {}

    /** What stays the same while the note is typed. */
    public function props(User $user, ?Document $document): array
    {
        return array_intersect_key($this->sales->props($user, $document), ['currencies' => true, 'uses' => true, 'vans' => true])
            + ['warehouses' => $this->sales->warehouses($user), 'findsOrders' => $this->permissions->can($user, DocType::named('sales_order'), PermissionType::Read)];
    }

    /** What follows the values on the form, as DeliveryNoteController::prepare left them. */
    public function info(array $data, User $user, ?Document $document): array
    {
        $shared = $this->sales->shared('delivery_note', ['update_stock' => true] + $data, $user, $document);
        if ($shared === []) {
            return [];
        }
        $company = Company::query()->findOrFail($data['company_id']);
        $submitted = $document && $document->docstatus !== DocStatus::Draft;
        $rows = collect($data['items'] ?? [])->map(fn ($row) => (object) $row)->values();
        // Who can't open orders sees the one their delivery is for, not any other.
        $mayRead = $this->permissions->can($user, DocType::named('sales_order'), PermissionType::Read);

        return $shared + [
            'company' => (int) $company->id,
            'state' => $document ? self::state($document) : 'draft',
            'order' => filled($data['sales_order_id'] ?? null) && ($mayRead || (int) $document?->sales_order_id === (int) $data['sales_order_id']) ? $this->order((int) $data['sales_order_id'], $company, $user, filled($data['set_warehouse_id'] ?? null) ? (int) $data['set_warehouse_id'] : null) : null,
            'places' => DB::table('warehouses')->whereIn('id', $rows->pluck('warehouse_id')->filter()->unique())->orderBy('id')->pluck('warehouse_name', 'id')->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all(),
            'sent' => $submitted ? $this->sent($document, $user) : null,
            'entries' => match (true) {
                ! SalesInvoiceScreen::seesBooks($user) => null,
                $submitted => SalesInvoiceScreen::posted('delivery_note', (int) $document->getKey()),
                default => ['rows' => SalesInvoiceScreen::byAccount($this->sales->costLines($company, $rows)), 'posted' => false],
            },
        ];
    }

    /** Where the delivery stands: draft, to_collect, on_way, to_invoice (received), invoiced or cancelled. */
    public static function state(object $note): string
    {
        $docstatus = $note->docstatus instanceof DocStatus ? $note->docstatus : DocStatus::from((int) $note->docstatus);

        return match (true) {
            $docstatus === DocStatus::Draft => 'draft',
            $docstatus === DocStatus::Cancelled => 'cancelled',
            $note->status === 'Completed' => 'invoiced',
            filled($note->received_on) => 'to_invoice',
            filled($note->delivery_van_id) => 'on_way',
            default => 'to_collect',
        };
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'draft' => __('Draft'), 'to_collect' => __('To collect'), 'on_way' => __('On the way'), 'to_invoice' => __('To invoice'),
            'invoiced' => __('Invoiced'), default => __('Cancelled'),
        };
    }

    /** A note's total for what the customer took: without what came back. */
    public static function taken(int $note, string $total): string
    {
        $rows = DB::table('delivery_note_items')->where(['parent_type' => 'delivery_note', 'parent_id' => $note])->get(['qty', 'came_back_qty', 'net_amount']);
        if ($rows->every(fn ($r) => bccomp((string) $r->came_back_qty, '0', 6) === 0)) {
            return $total;
        }
        $all = $rows->reduce(fn (string $s, $r) => bcadd($s, (string) $r->net_amount, 9), '0');
        $kept = $rows->reduce(fn (string $s, $r) => bcadd($s, bcdiv(bcmul((string) $r->net_amount, SellingChain::net($r), 12), (string) $r->qty, 9), 9), '0');

        return bccomp($all, '0', 9) > 0 ? bcadd(bcdiv(bcmul($total, $kept, 12), $all, 12), '0.0005', 3) : $total;
    }

    /**
     * The order and its lines, each with what is left to deliver; free goods stand with the line they were given on.
     *
     * @return array<string, mixed>|null null when it isn't theirs to see
     */
    private function order(int $id, Company $company, User $user, ?int $warehouse): ?array
    {
        $order = DB::table('sales_orders')->where('company_id', $company->id)->find($id);
        if (! $order || ! $this->permissions->canSee($user, DocType::named('sales_order'), $id)) {
            return null;
        }
        $rows = OrderProgress::of($id)->rows;
        $facts = $this->sales->items($rows->pluck('item_id')->map(fn ($item) => (int) $item)->unique()->values()->all());
        $units = DB::table('uoms')->whereIn('id', $rows->pluck('uom_id')->filter()->unique())->pluck('uom_name', 'id');
        $at = fn ($r) => $warehouse ?? (int) ($r->warehouse_id ?? 0);
        $stock = $this->sales->inStock($company, $rows->map(fn ($r) => [(int) $r->item_id, $at($r)])->values()->all());
        $plain = SalesInvoiceScreen::plain(...);

        $one = fn (object $r) => ['id' => (int) $r->id, 'item' => (int) $r->item_id, 'name' => $r->item_name, 'uom' => (int) $r->uom_id, 'unit' => $units[$r->uom_id] ?? '', 'goods' => (bool) $r->stocked,
            'ordered' => $plain((string) $r->qty), 'left' => self::leftOf($r), 'factor' => $plain((string) ($r->conversion_factor ?: '1')), 'price' => $plain((string) ($r->rate ?? '0')),
            'warehouse' => $r->warehouse_id ? (int) $r->warehouse_id : null, 'batch' => $facts[(int) $r->item_id]['batch'] ?? false, 'serial' => $facts[(int) $r->item_id]['serial'] ?? false,
            'stock' => $r->stocked && $at($r) ? $plain($stock["{$r->item_id}-{$at($r)}"] ?? '0') : null, 'stockUnit' => $facts[(int) $r->item_id]['unit'] ?? ''];
        $given = $rows->where('is_given_free', true)->values();
        $next = 0;
        $lines = $rows->where('is_given_free', false)->map(function ($r) use ($given, &$next, $one) {
            $free = bccomp((string) ($r->free_qty ?? '0') ?: '0', '0', 6) > 0 ? ($given[$next++] ?? null) : null;

            return $one($r) + ['gift' => (bool) $r->is_free_item, 'free' => $free ? $one($free) : null];
        })->values()->all();

        return ['id' => $id, 'name' => $order->name, 'url' => $this->url($user, 'sales_order', $id), 'customer' => DB::table('customers')->where('id', $order->customer_id)->value('customer_name'),
            'date' => Carbon::parse($order->posting_date)->toDateString(), 'by' => $order->delivery_date ? Carbon::parse($order->delivery_date)->toDateString() : null,
            'closed' => $order->status === 'Closed', 'lines' => $lines];
    }

    private static function leftOf(object $line): string
    {
        $left = SellingChain::left($line, 'delivered_qty');

        return bccomp($left, '0', 6) > 0 ? SalesInvoiceScreen::plain($left) : '0';
    }

    /** What became of a submitted note. */
    private function sent(Document $note, User $user): array
    {
        $plain = SalesInvoiceScreen::plain(...);
        $van = $note->delivery_van_id ? DB::table('warehouses')->find($note->delivery_van_id) : null;
        $rows = app(DocumentService::class)->rows($note, 'items');
        $facts = $this->sales->items($rows->pluck('item_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $units = DB::table('uoms')->whereIn('id', $rows->pluck('uom_id')->filter()->unique())->pluck('uom_name', 'id');
        $batches = DB::table('batches')->whereIn('id', $rows->pluck('batch_id')->filter()->unique())->pluck('batch_no', 'id');
        $invoices = DB::table('sales_invoices')->where('docstatus', '<', 2)->whereIn('id', DB::table('sales_invoice_items')->select('parent_id')->where('parent_type', 'sales_invoice')->whereIn('dn_detail_id', $rows->modelKeys()))
            ->orderBy('id')->get(['id', 'name', 'docstatus']);
        $back = fn (Collection $of) => $of->reduce(fn (string $s, $r) => bcadd($s, (string) ($r->came_back_qty ?? '0') ?: '0', 6), '0');
        [$free, $sold] = $rows->partition(fn ($r) => (bool) $r->is_free_item);

        return [
            'van' => DeliveryVan::label($van?->warehouse_name, $van?->sales_rep),
            'receivedBy' => $note->received_by, 'receivedOn' => $note->received_on ? Carbon::parse($note->received_on)->toDateString() : null,
            'back' => $plain($back($sold)), 'backFree' => $plain($back($free)),
            'invoiced' => $rows->contains(fn ($r) => bccomp((string) $r->billed_qty, '0', 6) > 0),
            'total' => $plain(self::taken((int) $note->getKey(), (string) $note->grand_total)),
            'invoices' => $invoices->map(fn ($i) => ['name' => $i->name, 'draft' => (int) $i->docstatus === 0, 'url' => $this->url($user, 'sales_invoice', (int) $i->id)])->all(),
            'rows' => $rows->map(fn ($r) => ['id' => (int) $r->getKey(), 'item' => (int) $r->item_id, 'name' => $r->item_name, 'unit' => $units[$r->uom_id] ?? '', 'qty' => $plain((string) $r->qty), 'free' => (bool) $r->is_free_item,
                'back' => $plain((string) ($r->came_back_qty ?? '0') ?: '0'), 'rate' => $plain((string) ($r->rate ?? '0')), 'amount' => $plain((string) ($r->amount ?? '0')), 'batch' => $batches[$r->batch_id] ?? null,
                'serial' => $facts[(int) $r->item_id]['serial'] ?? false, 'serials' => BatchSerial::parse($r->serial_nos), 'backSerials' => BatchSerial::parse($r->came_back_serials)])->values()->all(),
        ];
    }

    /**
     * Orders for the search box that still have something to deliver: by number or customer, the one wanted first on top.
     *
     * @return list<array{id: int, name: string, customer: string, by: string|null}>
     */
    public function findOrders(string $search, User $user): array
    {
        $docType = DocType::named('sales_order');
        if (trim($search) === '' || ! $this->permissions->can($user, $docType, PermissionType::Read)) {
            return [];
        }
        $found = (new DocumentList($docType, $user))->matching(trim($search), [], fn ($q, string $like) => $q->orWhereIn('sales_orders.customer_id',
            DB::table('customers')->select('id')->where(fn ($c) => $c->where('customer_name', 'ilike', $like)->orWhere('name', 'ilike', $like)->orWhere('phone', 'ilike', $like))))
            ->where('sales_orders.docstatus', 1)->whereIn('sales_orders.status', ['To Deliver and Bill', 'To Deliver'])->reorder()
            ->orderByRaw('lower(sales_orders.name) = ? desc', [mb_strtolower(trim($search))])->orderByRaw('sales_orders.delivery_date nulls last')->orderBy('sales_orders.id')->limit(self::FOUND)->get();
        $customers = DB::table('customers')->whereIn('id', $found->pluck('customer_id'))->pluck('customer_name', 'id');

        return $found->map(fn (Document $o) => ['id' => (int) $o->getKey(), 'name' => $o->name, 'customer' => $customers[$o->customer_id] ?? '',
            'by' => $o->delivery_date ? Carbon::parse($o->delivery_date)->toDateString() : null])->values()->all();
    }

    /**
     * A note for an order as it starts: everything that is left of it.
     *
     * @return array{values: array<string, mixed>, order: array<string, mixed>}|null null when there is nothing to deliver, or it isn't theirs to see
     */
    public function start(int $id, User $user): ?array
    {
        if (! $this->permissions->can($user, DocType::named('sales_order'), PermissionType::Read)) {
            return null;
        }
        $record = DB::table('sales_orders')->where('docstatus', 1)->whereIn('status', ['To Deliver and Bill', 'To Deliver'])->find($id);
        $order = $record ? $this->order($id, Company::query()->findOrFail($record->company_id), $user, $record->set_warehouse_id ? (int) $record->set_warehouse_id : null) : null;
        if (! $order) {
            return null;
        }
        $link = fn ($value) => $value === null ? null : (string) $value;
        $items = DB::table('sales_order_items')->where(['parent_type' => 'sales_order', 'parent_id' => $id])->orderBy('idx')->get()->filter(fn ($r) => self::leftOf($r) !== '0')
            ->map(fn ($r) => ['so_detail_id' => (int) $r->id, 'item_id' => $link($r->item_id), 'item_name' => $r->item_name, 'uom_id' => $link($r->uom_id), 'qty' => self::leftOf($r),
                'warehouse_id' => $link($r->warehouse_id), 'is_free_item' => (bool) $r->is_free_item])->values()->all();

        return ['order' => $order, 'values' => ['sales_order_id' => (string) $id, 'customer_id' => $link($record->customer_id), 'company_id' => $link($record->company_id), 'currency_id' => $link($record->currency_id),
            'conversion_rate' => (string) $record->conversion_rate, 'price_list_id' => $link($record->price_list_id), 'tax_template_id' => $link($record->tax_template_id), 'cost_center_id' => $link($record->cost_center_id),
            ...($record->set_warehouse_id ? ['set_warehouse_id' => (string) $record->set_warehouse_id] : []), 'taxes' => [], 'additional_discount_percentage' => null, 'discount_amount' => null, 'items' => $items]];
    }

    private function url(User $user, string $type, int $id): ?string
    {
        return $this->permissions->can($user, DocType::named($type), PermissionType::Read) ? "/next/d/{$type}/{$id}" : null;
    }

    /** "My delivery note form": what each switch shows, and what it can start as. */
    public static function options(): array
    {
        $vans = DB::table('warehouses')->where(['is_van' => true, 'is_enabled' => true])->exists();

        return [
            ['title' => __('Delivery'), 'options' => [
                ...($vans ? [['key' => 'van', 'label' => __('Who delivers it?'), 'fields' => ['delivery_van_id'], 'start' => 'delivery_van_id', 'simple' => true]] : []),
                ['key' => 'warehouse', 'label' => __('Goods leave from'), 'fields' => ['set_warehouse_id'], 'start' => 'set_warehouse_id', 'always' => true, 'simple' => true],
            ]],
            ['title' => __('More options'), 'options' => [
                ['key' => 'note', 'label' => __('Note printed on the delivery note'), 'fields' => ['remarks'], 'simple' => true],
                ['key' => 'price_list', 'label' => __('Price list'), 'help' => __('For a delivery without an order'), 'fields' => ['price_list_id'], 'start' => 'price_list_id'],
                ['key' => 'discount', 'label' => __('Discount on the whole delivery'), 'help' => __('For a delivery without an order'), 'fields' => ['additional_discount_percentage', 'discount_amount']],
                ['key' => 'territory', 'label' => __('Territory'), 'help' => __('Comes from the customer'), 'fields' => ['territory_id']],
            ]],
            ['title' => __('Accounting details'), 'options' => [
                ['key' => 'accounts', 'label' => __('Cost center'), 'help' => __('Stays closed until you open it'), 'fields' => ['cost_center_id']],
            ]],
        ];
    }
}

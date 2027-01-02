<?php

namespace App\Selling;

use App\Metadata\DocStatus;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Controllers\SalesOrderController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the sales order's own form design shows beside the document's fields (Aga, 2027-01-02): each line's stock while
 * it is typed, and once submitted how far it is, its deposit, and the deliveries and invoices made from it. It reads
 * only; every rule stays in SalesOrderController.
 */
final class SalesOrderScreen
{
    public function __construct(private readonly Permissions $permissions, private readonly SalesInvoiceScreen $sales, private readonly Deposits $deposits, private readonly Approvals $approvals) {}

    /** What stays the same while the order is typed. */
    public function props(User $user, ?Document $document): array
    {
        return array_intersect_key($this->sales->props($user, $document), ['currencies' => true, 'uses' => true, 'methods' => true]);
    }

    /** What follows the values on the form, as SalesOrderController::prepare left them. */
    public function info(array $data, User $user, ?Document $document): array
    {
        // An order takes nothing from stock, but what its warehouse lacks is worth knowing; without one, what the company lacks.
        $everywhere = blank($data['set_warehouse_id'] ?? null) && collect($data['items'] ?? [])->every(fn ($row) => blank(((array) $row)['warehouse_id'] ?? null));
        $shared = $this->sales->shared('sales_order', ['update_stock' => true] + $data, $user, $document, $everywhere);
        if ($shared === []) {
            return [];
        }
        $submitted = $document && $document->docstatus === DocStatus::Submitted;
        $company = Company::query()->findOrFail($data['company_id']);

        return $shared + [
            'deliverBy' => filled($data['delivery_date'] ?? null) ? Carbon::parse($data['delivery_date'])->toDateString() : null,
            'state' => $document ? self::state($document) : 'draft',
            'method' => $this->sales->usualMethod($company, $data),
            'order' => $submitted ? $this->order($document, $company, $user) : null,
        ];
    }

    /** Where the order stands: draft, to_deliver, part (delivered), to_invoice, done, closed or cancelled. */
    public static function state(Document $order): string
    {
        return match (true) {
            $order->docstatus === DocStatus::Draft => 'draft',
            $order->docstatus === DocStatus::Cancelled => 'cancelled',
            $order->status === 'Closed' => 'closed',
            $order->status === 'Completed' => 'done',
            $order->status === 'To Bill' => 'to_invoice',
            bccomp((string) $order->per_delivered, '0', 3) > 0 => 'part',
            default => 'to_deliver',
        };
    }

    /** How far a submitted order is. */
    private function order(Document $order, Company $company, User $user): array
    {
        $progress = OrderProgress::of((int) $order->getKey());
        $units = DB::table('uoms')->whereIn('id', $progress->rows->pluck('uom_id')->filter()->unique())->pluck('uom_name', 'id');
        $plain = SalesInvoiceScreen::plain(...);
        $given = $progress->rows->where('is_given_free', true)->values();
        $next = 0;
        $rows = $progress->rows->where('is_given_free', false)->map(function ($r) use ($given, &$next, $units, $plain) {
            $free = bccomp((string) ($r->free_qty ?? '0') ?: '0', '0', 6) > 0 ? ($given[$next++] ?? null) : null;

            return ['name' => $r->item_name, 'unit' => $units[$r->uom_id] ?? '', 'goods' => $r->stocked, 'gift' => (bool) $r->is_free_item, 'qty' => $plain((string) $r->qty), 'delivered' => $plain((string) $r->delivered_qty),
                'left' => $plain(OrderProgress::toDeliver($r)), 'rate' => $plain((string) ($r->rate ?? '0')), 'amount' => $plain((string) $r->amount),
                'free' => $free ? ['qty' => $plain((string) $free->qty), 'left' => $plain(OrderProgress::toDeliver($free)), 'unit' => $units[$free->uom_id] ?? ''] : null];
        })->values()->all();
        $left = fn (bool $free) => $progress->rows->filter(fn ($r) => (bool) $r->is_free_item === $free && bccomp(OrderProgress::toDeliver($r), '0', 6) > 0)->groupBy('uom_id')
            ->map(fn (Collection $of, $uom) => ['qty' => $plain($of->reduce(fn (string $s, $r) => bcadd($s, OrderProgress::toDeliver($r), 6), '0')), 'unit' => $units[$uom] ?? ''])->values()->all();
        $quotation = DB::table('quotations')->whereIn('id', DB::table('quotation_items')->select('parent_id')->whereIn('id', $progress->rows->pluck('quotation_detail_id')->filter()))->first(['id', 'name']);

        return [
            'delivered' => $progress->any(fn ($r) => $r->stocked ? (string) $r->qty : '0') ? $progress->share('delivered_qty', (string) $order->grand_total) : null,
            'invoiced' => $progress->share('billed_qty', (string) $order->grand_total),
            'rows' => $rows, 'left' => $left(false), 'leftFree' => $left(true),
            'short' => $this->sales->shortOf($company, $progress->rows->map(fn ($r) => (object) ['item_id' => $r->item_id, 'item_name' => $r->item_name, 'warehouse_id' => $r->warehouse_id,
                'stock_qty' => bcmul(OrderProgress::toDeliver($r), (string) ($r->conversion_factor ?: '1'), 6)])),
            'days' => $order->delivery_date ? (int) now()->startOfDay()->diffInDays(Carbon::parse($order->delivery_date)->startOfDay()) : null,
            'deliversWithNotes' => (bool) $company->uses_delivery_notes,
            'toInvoice' => $progress->any(OrderProgress::toInvoice(...)),
            // Asked beside the next step, when nothing says where the goods are.
            'warehouses' => in_array($order->status, ['Completed', 'Closed'], true) ? [] : app(SalesOrderController::class)->warehousesToAsk($order, $user),
            'quotation' => $quotation ? ['name' => $quotation->name, 'url' => $this->url($user, 'quotation', (int) $quotation->id)] : null,
            'deposit' => $this->deposit($order, $user),
            'made' => $this->made($progress->rows->pluck('id')->all(), $user),
            'closed' => $order->status === 'Closed' ? ['reason' => $order->closed_reason ? __($order->closed_reason) : null, 'deposit' => $order->closed_deposit] : null,
            'asksPin' => ! $this->approvals->canApprove($user),
        ];
    }

    /** The deposit: how much, how it was paid, and what became of it. */
    private function deposit(Document $order, User $user): ?array
    {
        $payment = $this->deposits->of((int) $order->getKey());
        if (! $payment) {
            return null;
        }
        $left = Deposits::left($payment);
        $refund = $this->deposits->refundOf((int) $payment->id);
        $method = fn (int $id) => DB::table('payment_entry_lines as l')->join('payment_methods as m', 'm.id', '=', 'l.payment_method_id')->where(['l.parent_type' => 'payment_entry', 'l.parent_id' => $id])->value('m.method_name');

        return ['name' => $payment->name, 'url' => $this->url($user, 'payment_entry', (int) $payment->id), 'date' => Carbon::parse($payment->posting_date)->toDateString(),
            'amount' => SalesInvoiceScreen::plain(Deposits::inCurrency($payment, (string) $payment->total_paid)), 'left' => bccomp($left, '0', 3) > 0 ? SalesInvoiceScreen::plain(Deposits::inCurrency($payment, $left)) : '0',
            'method' => $method((int) $payment->id), 'usedOn' => $this->deposits->usedOn((int) $payment->id)->pluck('name')->unique()->values()->all(),
            'back' => $refund ? ['name' => $refund->name, 'url' => $this->url($user, 'payment_entry', (int) $refund->id), 'date' => Carbon::parse($refund->posting_date)->toDateString(),
                'amount' => SalesInvoiceScreen::plain(Deposits::inCurrency($refund, (string) $refund->total_paid)), 'method' => $method((int) $refund->id)] : null];
    }

    /**
     * The deliveries and invoices made from it, drafts too, so nobody makes the same one twice.
     *
     * @param  list<int>  $lines
     * @return list<array{type: string, name: string, url: string|null, date: string, total: string, draft: bool, status: string}>
     */
    private function made(array $lines, User $user): array
    {
        return collect(['delivery_note' => 'delivery_notes', 'sales_invoice' => 'sales_invoices'])->flatMap(fn (string $table, string $type) => DB::table($table)->where('docstatus', '<', 2)
            ->whereIn('id', DB::table($type.'_items')->select('parent_id')->where('parent_type', $type)->whereIn('so_detail_id', $lines))->orderBy('posting_date')->orderBy('id')->get(['id', 'name', 'docstatus', 'status', 'posting_date', 'grand_total', ...($type === 'delivery_note' ? ['received_on', 'delivery_van_id'] : [])])
            ->map(fn ($d) => ['type' => $type, 'name' => $d->name, 'draft' => (int) $d->docstatus === 0, 'date' => Carbon::parse($d->posting_date)->toDateString(), 'total' => SalesInvoiceScreen::plain($type === 'delivery_note' ? DeliveryNoteScreen::taken((int) $d->id, (string) $d->grand_total) : (string) $d->grand_total),
                'status' => $type === 'delivery_note' ? DeliveryNoteScreen::stateLabel(DeliveryNoteScreen::state($d)) : self::madeStatus((int) $d->docstatus === 0 ? 'Draft' : (string) $d->status), 'url' => $this->url($user, $type, (int) $d->id)]))->values()->all();
    }

    private static function madeStatus(string $status): string
    {
        return match (true) {
            $status === 'Draft' => __('Draft'),
            $status === 'Paid' => __('Paid'),
            $status === 'Overdue' => __('Late'),
            $status === 'Partly Paid' => __('Part paid'),
            $status === 'Unpaid' => __('Not paid'),
            default => __($status),
        };
    }

    private function url(User $user, string $type, int $id): ?string
    {
        return $this->permissions->can($user, DocType::named($type), PermissionType::Read) ? "/next/d/{$type}/{$id}" : null;
    }

    /** "My sales order form": what each switch shows, and what it can start as. */
    public static function options(): array
    {
        return [
            ['title' => __('Order'), 'options' => [
                ['key' => 'deliver', 'label' => __('When do they want it?'), 'fields' => ['deliver_in'], 'start' => 'deliver_in', 'always' => true, 'simple' => true],
                ['key' => 'deposit', 'label' => __('Their deposit'), 'help' => __('Part of the price, paid before the goods arrive.'), 'fields' => ['paid_now_method_id', 'paid_now_amount'], 'simple' => true],
            ]],
            ['title' => __('Items and discounts'), 'options' => [
                ['key' => 'free', 'label' => __('Free quantity'), 'fields' => ['items.free_qty', 'items.free_uom_id'], 'simple' => true],
                ['key' => 'line_discount', 'label' => __('Discount in each row'), 'help' => __('Percent and amount'), 'fields' => ['items.discount_percentage', 'items.discount_amount'], 'simple' => true],
                ['key' => 'discount', 'label' => __('Discount on the whole order'), 'fields' => ['additional_discount_percentage', 'discount_amount'], 'simple' => true],
                ['key' => 'referral', 'label' => __('Referral code'), 'help' => __('Gives the discount by itself'), 'fields' => ['referral_code']],
            ]],
            ['title' => __('More options'), 'options' => [
                ['key' => 'warehouse', 'label' => __('Warehouse'), 'fields' => ['set_warehouse_id'], 'start' => 'set_warehouse_id', 'simple' => true],
                ['key' => 'price_list', 'label' => __('Price list'), 'fields' => ['price_list_id'], 'start' => 'price_list_id', 'simple' => true],
                ['key' => 'sales_person', 'label' => __('Sales person'), 'fields' => ['sales_person_id'], 'start' => 'sales_person_id', 'simple' => true],
                ['key' => 'territory', 'label' => __('Territory'), 'help' => __('Comes from the customer'), 'fields' => ['territory_id']],
                ['key' => 'note', 'label' => __('Note on the order'), 'fields' => ['remarks'], 'simple' => true],
            ]],
        ];
    }
}

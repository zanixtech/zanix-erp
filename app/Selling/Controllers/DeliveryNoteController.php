<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Forms\Input;
use App\Inventory\BatchSerial;
use App\Inventory\Bundles;
use App\Inventory\DamagedGoods;
use App\Metadata\DocStatus;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\DeliveryNoteScreen;
use App\Selling\DeliveryReceipt;
use App\Selling\DeliveryVan;
use App\Selling\SellingChain;
use App\Selling\StockOut;
use App\Selling\Visits;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delivery Note (spec §6.3, ERPNext style): the goods leave stock and their
 * cost is posted; the invoice made from it posts the sale and doesn't move
 * stock again. Afterwards it says who received the goods, and what came back
 * because they didn't take it (DeliveryReceipt).
 */
class DeliveryNoteController extends TransactionController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
        private readonly StockOut $stockOut,
    ) {}

    protected function hasCogsAccount(): bool
    {
        return true;
    }

    protected function kind(): string
    {
        return 'sales';
    }

    protected function partyField(): string
    {
        return 'customer_id';
    }

    protected function partyType(): string
    {
        return 'customer';
    }

    public function prepare(array $data): array
    {
        $data = $this->prepareLines($this->asOrdered($data));
        foreach ($data['items'] ?? [] as $i => $row) {
            $data['items'][$i]['warehouse_id'] = ($row['warehouse_id'] ?? null) ?: ($data['set_warehouse_id'] ?? null);
        }

        return $data;
    }

    /**
     * Goods of an order go out as they were ordered: its prices, currency, taxes and discounts, each in proportion to
     * what goes out. What is typed on the note is only how many, from where and with whom.
     */
    private function asOrdered(array $data): array
    {
        $links = array_filter(array_map(fn ($row) => (int) ($row['so_detail_id'] ?? 0), $data['items'] ?? []));
        $lines = $links ? DB::table('sales_order_items')->where('parent_type', 'sales_order')->whereIn('id', $links)->get()->keyBy('id') : collect();
        if ($lines->isEmpty()) {
            return $data; // the order chosen stays chosen while nothing of it goes out yet
        }
        $going = [];
        foreach ($data['items'] as $i => $row) {
            if (! ($line = $lines->get($row['so_detail_id'] ?? 0))) {
                continue;
            }
            $qty = Decimal::is($row['qty'] ?? null) && bccomp((string) $row['qty'], '0', 6) > 0 ? (string) $row['qty'] : '0';
            $going[$line->id] = bcadd($going[$line->id] ?? '0', $qty, 6);
            $data['items'][$i] = ['rate' => $line->rate, 'discount_percentage' => $line->discount_percentage,
                'discount_amount' => $line->discount_amount === null ? null : SellingChain::part((string) $line->discount_amount, $qty, (string) $line->qty)] + $row;
        }

        $orders = $lines->pluck('parent_id')->unique();
        $order = $orders->count() === 1 ? Document::for(DocType::named('sales_order'))->newQuery()->find($orders->first()) : null;
        $data['sales_order_id'] = $order?->getKey();
        if (! $order) {
            return $data;
        }
        foreach (['price_list_id', 'conversion_rate', 'cost_center_id', 'set_warehouse_id', 'tax_template_id'] as $field) {
            $data[$field] = ($data[$field] ?? null) ?: $order->getAttribute($field);
        }
        if (empty($data['taxes'])) {
            $data['taxes'] = $this->documents->rows($order, 'taxes')->map(fn ($t) => $t->only(['account_id', 'rate', 'description', 'included_in_price']))->all();
        }

        return ['currency_id' => $order->currency_id] + app(SellingChain::class)->discount($order, 'delivery_note',
            $lines->filter(fn ($line) => bccomp($going[$line->id] ?? '0', '0', 6) > 0), fn ($line) => $going[$line->id], false) + $data;
    }

    /** A promotion gave its goods on the order already, whether they go out now or later. */
    protected function withGivenFree(array $rows): array
    {
        return array_filter(array_column($rows, 'so_detail_id'))
            ? array_values(array_filter($rows, fn ($row) => empty($row['is_free_item']) || filled($row['so_detail_id'] ?? null))) : $rows;
    }

    protected function rowErrors(int $i, int $n, object $item, array $row, array $data, Company $company): array
    {
        $isBundle = Bundles::is((int) $item->id);
        if (! $item->is_stock_item && ! $isBundle) {
            return [];
        }
        $warehouse = DB::table('warehouses')->find($row['warehouse_id'] ?? null);
        if (! $warehouse || (int) $warehouse->company_id !== $company->id || $warehouse->is_group || $warehouse->is_transit) {
            return ["items.{$i}.warehouse_id" => __('Row :n: choose the warehouse the goods leave from (or one above the table).', ['n' => $n])];
        }
        if ($warehouse->is_damaged) {
            return ["items.{$i}.warehouse_id" => DamagedGoods::notForSale($n, $warehouse)];
        }

        return $isBundle ? [] : app(BatchSerial::class)->rowErrors("items.{$i}", $n, $item, $row + ['qty_in_stock_unit' => $row['stock_qty'] ?? '0', 'from_warehouse_id' => $warehouse->id],
            Carbon::parse($data['posting_date'])->toDateString());
    }

    protected function documentErrors(array $data, ?Document $existing): array
    {
        $errors = SellingChain::linkErrors($data, ['so_detail_id' => ['sales_order_items', 'sales_orders']]) + DeliveryVan::errors($data);
        if (filled($data['sales_order_id'] ?? null) && array_filter(array_column($data['items'] ?? [], 'so_detail_id')) === []) {
            $errors['sales_order_id'] = __('None of these items come from the order. Choose the order again, or choose "No order".');
        }

        return $errors;
    }

    public function beforeSubmit(Document $document): void
    {
        parent::beforeSubmit($document);
        Visits::requireCheckIn((int) $document->company_id, (int) $document->customer_id);
        $company = Company::query()->findOrFail($document->company_id);
        if (! $company->default_inventory_account_id || ! $company->default_cogs_account_id) {
            throw ValidationException::withMessages(['company_id' => __('Set the company\'s stock and cost of goods sold accounts (Setup → Company → Stock) first.')]);
        }
    }

    public function onSubmit(Document $document): void
    {
        // A corrected copy starts again: nobody has received it yet.
        DB::table('delivery_notes')->where('id', $document->getKey())->update(['received_by' => null, 'received_on' => null]);
        DB::table('delivery_note_items')->where(['parent_type' => 'delivery_note', 'parent_id' => $document->getKey()])->update(['came_back_qty' => 0, 'came_back_serials' => null, 'billed_qty' => 0]);
        $company = Company::query()->findOrFail($document->company_id);
        $date = $document->posting_date->toDateString();
        if ($lines = $this->stockOut->post($document, $company, $this->documents->rows($document, 'items')->values(), $date)) {
            $this->ledger->post($document, $company->id, $date, $lines, auth()->user());
        }
        app(SellingChain::class)->apply($document, 1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        app(SellingChain::class)->refresh('delivery_note', $document->getKey());
    }

    public function beforeCancel(Document $document): void
    {
        $rows = DB::table('delivery_note_items')->where(['parent_type' => 'delivery_note', 'parent_id' => $document->getKey()])->pluck('id');
        $invoices = DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')
            ->whereIn('dn_detail_id', $rows)->where('sales_invoices.docstatus', 1)->pluck('sales_invoices.name')->unique();
        if ($invoices->isNotEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('This delivery was already invoiced (:names). Cancel the invoices first.', ['names' => $invoices->join(', ')])]);
        }
    }

    public function onCancel(Document $document): void
    {
        $this->stockOut->cancel($document);
        $this->ledger->reverse($document, auth()->user());
        app(SellingChain::class)->apply($document, -1, ['so_detail_id' => ['sales_order_items', 'delivered_qty', 'sales_order']]);
        DB::table('delivery_notes')->where('id', $document->getKey())->update(['status' => 'Cancelled']);
    }

    /** The steps its own design offers: who received it, and the invoice. */
    public function actions(): array
    {
        $may = fn (User $user, PermissionType $what, string $type = 'delivery_note') => app(Permissions::class)->can($user, DocType::named($type), $what);

        return [
            new DocumentAction('received', __('They received it'), 'heroicon-o-check',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && ! $d->received_on && $may($u, PermissionType::Write),
                fn (Document $d, User $u, array $data) => app(DeliveryReceipt::class)->confirm($d, $u, $data),
                __('The delivery is confirmed.'), [
                    Input::text('name', __('Who received it?'))->maxLength(140),
                    Input::select('took', __('Did they take everything?'), ['all' => __('Yes'), 'part' => __('Not all of it')]),
                    Input::textarea('back', __('Came back')),
                ], hidden: true),
            new DocumentAction('makeInvoice', __('Make the invoice'), 'heroicon-o-document-currency-dollar',
                fn (Document $d, User $u) => $d->docstatus === DocStatus::Submitted && $d->status === 'To Bill' && $may($u, PermissionType::Create, 'sales_invoice'),
                fn (Document $d, User $u) => app(SellingChain::class)->make($d, 'sales_invoice', $u, SellingChain::toInvoice(...), ['update_stock' => false]),
                __('Invoice created as a draft.'), hidden: true),
        ];
    }

    /** Its own design in the React screens (Aga, 2027-01-02). */
    public function screen(): ?string
    {
        return 'delivery_note';
    }

    public function screenProps(User $user, ?Document $document): array
    {
        return app(DeliveryNoteScreen::class)->props($user, $document);
    }

    public function screenInfo(array $data, User $user, ?Document $document = null): array
    {
        return app(DeliveryNoteScreen::class)->info($data, $user, $document);
    }

    public function personalForm(): array
    {
        return DeliveryNoteScreen::options();
    }

    public function alwaysShown(): array
    {
        return ['customer_id', 'sales_order_id', 'currency_id', 'conversion_rate'];
    }
}

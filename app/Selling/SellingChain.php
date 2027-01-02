<?php

namespace App\Selling;

use App\Inventory\BatchSerial;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The selling and buying chains (spec §6.3): each document is made from the
 * one before with one click, copying only what is left, and rows stay linked
 * so an order knows what was delivered or received, and billed. Progress is
 * recalculated from the linked rows when documents are submitted or cancelled.
 */
class SellingChain
{
    /** Row link column on the target's rows, per source doc type. */
    public const LINK = ['quotation' => 'quotation_detail_id', 'sales_order' => 'so_detail_id', 'delivery_note' => 'dn_detail_id',
        'purchase_request' => 'mr_detail_id', 'purchase_order' => 'po_detail_id', 'purchase_receipt' => 'pr_detail_id'];

    /** Order links a delivery or receipt line carries on to its invoice line. */
    private const CARRY = ['so_detail_id', 'po_detail_id'];

    public function __construct(private readonly DocumentService $documents) {}

    /**
     * A draft $target from $source with each row's remaining quantity
     * ($remaining returns it, in the row's unit; 0 leaves the row out).
     */
    public function make(Document $source, string $target, User $user, callable $remaining, array $header = []): Document
    {
        $sourceType = $source->docType()->name;
        $link = self::LINK[$sourceType];
        // A quantity given free goes along on its line where the next document has one too; else its own line does.
        // What is made from an order keeps the order's own free lines: each part delivered or invoiced counts on them.
        $givesFree = $sourceType !== 'sales_order' && DocType::named($target)->childDocType(DocType::named($target)->field('items'))->field('free_qty') !== null;
        $rows = $this->documents->rows($source, 'items')->filter(fn ($r) => bccomp($remaining($r), '0', 6) > 0 && ! ($givesFree && $r->getAttribute('is_given_free')))->values();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['items' => __('Everything on :name has already been done for this step.', ['name' => $source->name])]);
        }

        return $this->draft($source, $target, $user, $remaining, $header, $rows, $link, $givesFree);
    }

    /**
     * An invoice for what was delivered of an order and not invoiced yet. Its lines come from the delivery notes, so
     * they count as invoiced too, with what isn't goods ($services) from the order itself.
     */
    public function invoiceDelivered(Document $order, User $user, bool $services): Document
    {
        $left = [];
        foreach (OrderProgress::of((int) $order->getKey())->rows as $row) {
            $left[(int) $row->id] = $row->stocked ? OrderProgress::toInvoice($row) : ($services ? OrderProgress::ahead($row) : '0');
        }
        $notes = Document::for(DocType::named('delivery_note'))->newQuery()->where('docstatus', 1)->whereIn('id', DB::table('delivery_note_items')->select('parent_id')
            ->where('parent_type', 'delivery_note')->whereIn('so_detail_id', array_keys($left)))->orderBy('posting_date')->orderBy('id')->get();
        $rows = collect();
        $take = [];
        $add = function (Document $row, int $line, string $most) use (&$left, &$take, $rows) {
            $qty = bccomp($most, $left[$line], 6) < 0 ? $most : $left[$line];
            if (bccomp($qty, '0', 6) > 0) {
                $left[$line] = bcsub($left[$line], $qty, 6);
                $take[spl_object_id($row)] = $qty;
                $rows->push($row);
            }
        };
        foreach ($notes as $note) {
            foreach ($this->documents->rows($note, 'items') as $row) {
                isset($left[(int) $row->so_detail_id]) && $add($row, (int) $row->so_detail_id, self::toInvoice($row));
            }
        }
        $delivered = $rows->count();
        foreach ($services ? $this->documents->rows($order, 'items') : [] as $row) {
            OrderProgress::isGoods((int) $row->item_id) || $add($row, (int) $row->getKey(), (string) $row->qty);
        }
        if ($delivered === 0) {
            throw ValidationException::withMessages(['items' => __('Everything that was delivered is invoiced already.')]);
        }

        return $this->draft($order, 'sales_invoice', $user, fn ($r) => $take[spl_object_id($r)], ['update_stock' => false], $rows,
            fn ($r) => $r->docType()->name === 'delivery_note_item' ? 'dn_detail_id' : 'so_detail_id', false);
    }

    /** @param  string|callable(Document): string  $link  the column that ties a new line to the one it comes from */
    private function draft(Document $source, string $target, User $user, callable $remaining, array $header, Collection $rows, string|callable $link, bool $givesFree): Document
    {
        return DB::transaction(function () use ($source, $target, $user, $remaining, $header, $link, $rows, $givesFree) {
            $code = $this->carriesCode($source, $target);
            $party = array_filter(['customer_id' => $source->getAttribute('customer_id'), 'supplier_id' => $source->getAttribute('supplier_id')]);
            $draft = $this->documents->create(DocType::named($target), $header + $party + [
                'company_id' => $source->company_id, 'posting_date' => now()->toDateString(),
                'currency_id' => $source->getAttribute('currency_id'), 'conversion_rate' => $source->getAttribute('conversion_rate'), 'price_list_id' => $source->getAttribute('price_list_id'),
                'tax_template_id' => $source->getAttribute('tax_template_id'), 'cost_center_id' => $source->getAttribute('cost_center_id'),
                'set_warehouse_id' => $source->getAttribute('set_warehouse_id'),
                ...($source->getAttribute('print_item_images') && DocType::named($target)->field('print_item_images') ? ['print_item_images' => true] : []),
                ...($source->getAttribute('territory_id') && DocType::named($target)->field('territory_id') ? ['territory_id' => $source->getAttribute('territory_id')] : []),
                ...collect(['sales_person_id', ...($code ? ['referral_code'] : [])])->filter(fn ($f) => filled($source->getAttribute($f)) && DocType::named($target)->field($f))->mapWithKeys(fn ($f) => [$f => $source->getAttribute($f)])->all(),
                ...$this->discount($source, $target, $rows, $remaining, $code),
                // A delivery note says which order it is for, and its note is printed for the driver and the customer.
                'remarks' => $target === 'delivery_note' ? null : __('From :name', ['name' => $source->name]),
                'taxes' => $source->docType()->tableFields()->contains('fieldname', 'taxes')
                    ? $this->documents->rows($source, 'taxes')->map(fn ($t) => $t->only(['account_id', 'rate', 'description', 'included_in_price']))->all() : [],
                'items' => $rows->map(fn ($r) => array_filter([
                    'item_id' => $r->item_id, 'qty' => $remaining($r), 'uom_id' => $r->uom_id,
                    'rate' => $r->getAttribute('rate') !== null ? (string) $r->rate : null, 'discount_percentage' => $r->getAttribute('discount_percentage'),
                    // Off the whole row: an order billed in parts gives each its share.
                    'discount_amount' => $r->getAttribute('discount_amount') === null ? null : self::part((string) $r->discount_amount, $remaining($r), (string) $r->qty),
                    'warehouse_id' => $r->getAttribute('warehouse_id'), 'cost_center_id' => $r->getAttribute('cost_center_id'),
                    ...($givesFree ? ['free_qty' => $r->getAttribute('free_qty'), 'free_uom_id' => $r->getAttribute('free_uom_id')] : []),
                    'batch_id' => $r->getAttribute('batch_id'), 'serial_nos' => self::serialsKept($r),
                    // A delivery or receipt line passes its order line on, so the order counts the invoice as billed.
                    ...collect(self::CARRY)->mapWithKeys(fn ($c) => [$c => $r->getAttribute($c)])->all(),
                    (is_string($link) ? $link : $link($r)) => $r->getKey(),
                ], fn ($v) => $v !== null))->all(),
            ], $user);

            return $draft;
        });
    }

    /**
     * The discount off the whole document carries along (ERPNext's additional discount): a % as it
     * is; an amount in proportion to what is left, so billing an order in parts doesn't give it twice.
     *
     * @return array<string, string|null>
     */
    public function discount(Document $source, string $target, $rows, callable $remaining, bool $carriesCode): array
    {
        if (! DocType::named($target)->field('discount_amount') || $source->getAttribute('discount_amount') === null) {
            return [];
        }
        // A referral code's discount goes along with its code; a document without codes takes it as an amount.
        $referral = $carriesCode ? '0' : ((string) ($source->getAttribute('referral_discount') ?? '0') ?: '0');
        $percent = (string) ($source->getAttribute('additional_discount_percentage') ?? '0');
        if (bccomp($percent, '0', 9) > 0 && bccomp($referral, '0', 3) === 0) {
            return ['additional_discount_percentage' => $percent, 'discount_amount' => null];
        }
        // An order invoiced in parts: the first invoice used the code, the next take what it left.
        $rest = '0';
        if (! $carriesCode && $target === 'sales_invoice' && $source->docType()->name === 'sales_order') {
            $rest = bcsub($referral, (string) $this->invoicesWithCode($source)->sum('referral_discount'), 3);
            [$rest, $referral] = [bccomp($rest, '0', 3) > 0 ? $rest : '0', '0'];
        }
        $off = bcadd((string) $source->discount_amount, $referral, 3);
        $total = (string) ($source->getAttribute('total') ?? '0');
        if (bccomp($off, '0', 3) <= 0 || bccomp($total, '0', 3) <= 0) {
            return ['additional_discount_percentage' => null, 'discount_amount' => $rest];
        }
        $left = $rows->reduce(fn (string $s, $r) => bcadd($s, bcdiv(bcmul((string) ($r->amount ?? '0'), $remaining($r), 12), (string) $r->qty, 9), 9), '0');

        return ['additional_discount_percentage' => null, 'discount_amount' => bcadd(bcadd(bcdiv(bcmul($off, $left, 12), $total, 12), '0.0005', 3), $rest, 3)];
    }

    /** Whether the next document takes the referral code itself: an order's code counts once, on its first invoice. */
    private function carriesCode(Document $source, string $target): bool
    {
        return DocType::named($target)->field('referral_code') !== null
            && ! ($target === 'sales_invoice' && $source->docType()->name === 'sales_order' && $source->getAttribute('referral_code_id') && $this->invoicesWithCode($source)->exists());
    }

    /** The submitted invoices of an order that used its referral code. */
    private function invoicesWithCode(Document $order): Builder
    {
        return DB::table('sales_invoices')->where(['docstatus' => 1, 'referral_code_id' => $order->getAttribute('referral_code_id')])->whereIn('id', DB::table('sales_invoice_items')->select('parent_id')
            ->where('parent_type', 'sales_invoice')->whereIn('so_detail_id', DB::table('sales_order_items')->select('id')->where(['parent_type' => 'sales_order', 'parent_id' => $order->getKey()])));
    }

    /** An amount on a row, for some of the row's quantity. */
    public static function part(string $amount, string $qty, string $of): string
    {
        return bccomp($qty, $of, 9) === 0 ? $amount : bcadd(bcdiv(bcmul($amount, $qty, 12), $of, 12), '0.0005', 3);
    }

    /**
     * Each linked line must come from a submitted document of the same
     * customer and company, for the same item in the same unit.
     *
     * @param  array<string, array{0: string, 1: string}>  $links  link column => [source rows table, source doc table]
     * @return array<string, string> errors
     */
    public static function linkErrors(array $data, array $links): array
    {
        $errors = [];
        foreach ($data['items'] ?? [] as $i => $row) {
            foreach ($links as $column => [$rowsTable, $docTable]) {
                if (blank($row[$column] ?? null)) {
                    continue;
                }
                $source = DB::table($rowsTable)->join($docTable, "{$docTable}.id", '=', "{$rowsTable}.parent_id")->where("{$rowsTable}.id", $row[$column])
                    ->first(["{$rowsTable}.item_id", "{$rowsTable}.uom_id", "{$docTable}.*"]);
                $partyField = $source && property_exists($source, 'customer_id') ? 'customer_id' : (($source && property_exists($source, 'supplier_id')) ? 'supplier_id' : null);
                $samePart = ! $partyField || (int) $source->{$partyField} === (int) ($data[$partyField] ?? 0);
                if (! $source || (int) $source->docstatus !== 1 || ! $samePart || (int) $source->company_id !== (int) ($data['company_id'] ?? 0)) {
                    $errors["items.{$i}.item_id"] = __('Row :n: this line comes from a document that isn\'t a submitted one of this customer or supplier. Make it again from the source document.', ['n' => $i + 1]);
                } elseif ((int) $source->item_id !== (int) $row['item_id'] || (int) $source->uom_id !== (int) ($row['uom_id'] ?? 0)) {
                    $errors["items.{$i}.item_id"] = __('Row :n: this line comes from :name, so keep its item and unit; change only the quantity.', ['n' => $i + 1, 'name' => $source->name]);
                }
            }
        }

        return $errors;
    }

    /** What is left on a source row for the next step (in the row's unit). */
    public static function left(object $row, string $doneColumn): string
    {
        return bcsub(self::net($row), (string) ($row->{$doneColumn} ?? '0'), 6);
    }

    /** What a line stands for: its quantity, less what came back of a delivery the customer didn't take all of. */
    public static function net(object $row): string
    {
        return bcsub((string) $row->qty, (string) ($row->came_back_qty ?? '0') ?: '0', 6);
    }

    /**
     * What is left to invoice of a delivered line. An order invoiced before its delivery was invoiced without the
     * note, so the note never has more left than its order line does.
     */
    public static function toInvoice(object $row): string
    {
        $left = self::left($row, 'billed_qty');
        $order = filled($row->so_detail_id ?? null) ? DB::table('sales_order_items')->where('id', $row->so_detail_id)->first(['delivered_qty', 'billed_qty']) : null;
        if ($order && bccomp($ordered = bcsub((string) $order->delivered_qty, (string) $order->billed_qty, 6), $left, 6) < 0) {
            $left = $ordered;
        }

        return bccomp($left, '0', 6) > 0 ? $left : '0';
    }

    /** A line's serial numbers, without those that came back. */
    private static function serialsKept(object $row): ?string
    {
        $back = BatchSerial::parse($row->getAttribute('came_back_serials'));

        return $back === [] ? $row->getAttribute('serial_nos') : implode("\n", array_diff(BatchSerial::parse($row->getAttribute('serial_nos')), $back));
    }

    /**
     * Adds (+1) or removes (-1) a submitted document's quantities on the rows it came from,
     * refusing more than is left, and refreshes those documents' progress.
     */
    public function apply(Document $document, int $sign, array $targets): void
    {
        $table = $document->docType()->childDocType($document->docType()->tableFields()->firstWhere('fieldname', 'items'))->table_name;
        $rows = DB::table($table)->where(['parent_type' => $document->docType()->name, 'parent_id' => $document->getKey()])->orderBy('idx')->get();
        $touched = [];

        foreach ($targets as $linkColumn => [$sourceRows, $doneColumn, $sourceType]) {
            foreach ($rows as $row) {
                if (! $row->{$linkColumn}) {
                    continue;
                }
                $source = DB::table($sourceRows)->where('id', $row->{$linkColumn})->lockForUpdate()->first();
                if (! $source) {
                    continue;
                }
                $done = bcadd((string) $source->{$doneColumn}, bcmul(self::net($row), (string) $sign, 6), 6);
                $most = self::net($source);
                if ($sign > 0 && bccomp($done, $most, 6) > 0) {
                    throw ValidationException::withMessages(['items' => __('Row :n: :item would be more than the :qty on the order or delivery (:done already done).', [
                        'n' => $row->idx, 'item' => $row->item_name, 'qty' => rtrim(rtrim($most, '0'), '.') ?: '0', 'done' => rtrim(rtrim((string) $source->{$doneColumn}, '0'), '.') ?: '0',
                    ])]);
                }
                // A closed order keeps only the invoicing of what was delivered.
                if ($sign > 0 && $sourceType === 'sales_order' && ($doneColumn === 'delivered_qty' || (OrderProgress::isGoods((int) $source->item_id) && bccomp($done, (string) $source->delivered_qty, 6) > 0))
                    && ($closed = DB::table('sales_orders')->where(['id' => $source->parent_id, 'status' => 'Closed'])->value('name'))) {
                    throw ValidationException::withMessages(['items' => __('Row :n: :order is closed, so nothing more of it is delivered. Open the order again first.', ['n' => $row->idx, 'order' => $closed])]);
                }
                DB::table($sourceRows)->where('id', $source->id)->update([$doneColumn => $done]);
                $touched[$sourceType][$source->parent_id] = true;
            }
        }

        foreach ($touched as $type => $ids) {
            foreach (array_keys($ids) as $id) {
                $this->refresh($type, (int) $id);
            }
        }
    }

    /** Recalculates a document's progress and status from its rows. */
    public function refresh(string $type, int $id): void
    {
        $rows = DB::table($type.'_items')->where(['parent_type' => $type, 'parent_id' => $id])->get();
        // A bundle keeps no stock, but its items are delivered; buying one receives nothing.
        $percent = function (string $column, bool $stockOnly) use ($rows, $type) {
            $counted = $stockOnly ? $rows->filter(fn ($r) => $type === 'sales_order' ? OrderProgress::isGoods((int) $r->item_id) : DB::table('items')->where('id', $r->item_id)->value('is_stock_item')) : $rows;
            $total = $counted->reduce(fn (string $s, $r) => bcadd($s, (string) $r->qty, 6), '0');

            return bccomp($total, '0', 6) === 0 ? '100' : bcdiv(bcmul($counted->reduce(fn (string $s, $r) => bcadd($s, (string) $r->{$column}, 6), '0'), '100', 6), $total, 3);
        };

        if ($type === 'purchase_request') {
            $ordered = $percent('ordered_qty', false);
            DB::table('purchase_requests')->where('id', $id)->update(['per_ordered' => $ordered, 'status' => match (true) {
                bccomp($ordered, '100', 3) >= 0 => 'Ordered', bccomp($ordered, '0', 3) > 0 => 'Partly Ordered', default => 'Pending',
            }]);

            return;
        }
        if ($type === 'purchase_receipt') {
            $billed = $percent('billed_qty', false);
            DB::table('purchase_receipts')->where('id', $id)->update(['per_billed' => $billed, 'status' => bccomp($billed, '100', 3) >= 0 ? 'Completed' : 'To Bill']);

            return;
        }
        if ($type === 'purchase_order') {
            $received = $percent('received_qty', true);
            $billed = $percent('billed_qty', false);
            DB::table('purchase_orders')->where('id', $id)->update(['per_received' => $received, 'per_billed' => $billed, 'status' => match (true) {
                bccomp($received, '100', 3) >= 0 && bccomp($billed, '100', 3) >= 0 => 'Completed',
                bccomp($received, '100', 3) >= 0 => 'To Bill',
                bccomp($billed, '100', 3) >= 0 => 'To Receive',
                default => 'To Receive and Bill',
            }]);

            return;
        }

        if ($type === 'quotation') {
            $ordered = DB::table('sales_order_items')->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.parent_id')
                ->whereIn('sales_order_items.quotation_detail_id', $rows->pluck('id'))->where('sales_orders.docstatus', 1)->exists()
                || DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')
                    ->whereIn('sales_invoice_items.quotation_detail_id', $rows->pluck('id'))->where('sales_invoices.docstatus', 1)->exists();
            // The customer agreed, even when what was made from it is cancelled again.
            DB::table('quotations')->where(['id' => $id, 'docstatus' => 1])->when(! $ordered, fn ($q) => $q->where('status', 'Ordered'))->update(['status' => $ordered ? 'Ordered' : 'Said Yes']);

            return;
        }

        if ($type === 'delivery_note') {
            $sum = fn (callable $of) => $rows->reduce(fn (string $s, $r) => bcadd($s, $of($r), 6), '0');
            [$taken, $left] = [$sum(self::net(...)), $sum(self::toInvoice(...))];
            $billed = bccomp($left, '0', 6) <= 0 ? '100' : bcdiv(bcmul(bcsub($taken, $left, 6), '100', 6), $taken, 3);
            DB::table('delivery_notes')->where(['id' => $id, 'docstatus' => 1])->update(['per_billed' => $billed, 'status' => bccomp($left, '0', 6) <= 0 ? 'Completed' : 'To Bill']);

            return;
        }

        $billed = $percent('billed_qty', false);
        $delivered = $percent('delivered_qty', true);
        $status = match (true) {
            bccomp($delivered, '100', 3) >= 0 && bccomp($billed, '100', 3) >= 0 => 'Completed',
            bccomp($delivered, '100', 3) >= 0 => 'To Bill',
            bccomp($billed, '100', 3) >= 0 => 'To Deliver',
            default => 'To Deliver and Bill',
        };
        // A closed order stays closed until someone opens it again.
        $closed = DB::table('sales_orders')->where('id', $id)->value('status') === 'Closed';
        DB::table('sales_orders')->where('id', $id)->update(['per_delivered' => $delivered, 'per_billed' => $billed] + ($closed ? [] : ['status' => $status]));
        // What is invoiced on the order itself is no longer left on its deliveries.
        DB::table('delivery_note_items')->join('delivery_notes', 'delivery_notes.id', '=', 'delivery_note_items.parent_id')->where('delivery_notes.docstatus', 1)
            ->whereIn('so_detail_id', $rows->pluck('id'))->distinct()->pluck('delivery_notes.id')->each(fn ($note) => $this->refresh('delivery_note', (int) $note));
    }

    public static function company(Document $document): Company
    {
        return Company::query()->findOrFail($document->company_id);
    }
}

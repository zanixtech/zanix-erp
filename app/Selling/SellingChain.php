<?php

namespace App\Selling;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The selling chain (spec §6.3): each document is made from the one before
 * with one click, copying only what is left, and rows stay linked so the
 * order knows what was delivered and billed. Progress is recalculated from
 * the linked rows when documents are submitted or cancelled.
 */
class SellingChain
{
    /** Row link column on the target's rows, per source doc type. */
    public const LINK = ['quotation' => 'quotation_detail_id', 'sales_order' => 'so_detail_id', 'delivery_note' => 'dn_detail_id'];

    public function __construct(private readonly DocumentService $documents) {}

    /**
     * A draft $target from $source with each row's remaining quantity
     * ($remaining returns it, in the row's unit; 0 leaves the row out).
     */
    public function make(Document $source, string $target, User $user, callable $remaining, array $header = []): Document
    {
        $sourceType = $source->docType()->name;
        $link = self::LINK[$sourceType];
        $rows = $this->documents->rows($source, 'items')->filter(fn ($r) => bccomp($remaining($r), '0', 6) > 0)->values();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['items' => __('Everything on :name has already been done for this step.', ['name' => $source->name])]);
        }

        return DB::transaction(function () use ($source, $target, $user, $remaining, $header, $link, $rows) {
            $draft = $this->documents->create(DocType::named($target), $header + [
                'customer_id' => $source->customer_id, 'company_id' => $source->company_id, 'posting_date' => now()->toDateString(),
                'currency_id' => $source->currency_id, 'conversion_rate' => $source->conversion_rate, 'price_list_id' => $source->price_list_id,
                'tax_template_id' => $source->tax_template_id, 'cost_center_id' => $source->cost_center_id,
                'set_warehouse_id' => $source->getAttribute('set_warehouse_id'),
                'remarks' => __('From :name', ['name' => $source->name]),
                'taxes' => $this->documents->rows($source, 'taxes')->map(fn ($t) => $t->only(['account_id', 'rate', 'description', 'included_in_price']))->all(),
                'items' => $rows->map(fn ($r) => array_filter([
                    'item_id' => $r->item_id, 'qty' => $remaining($r), 'uom_id' => $r->uom_id, 'rate' => (string) $r->rate,
                    'warehouse_id' => $r->getAttribute('warehouse_id'), 'cost_center_id' => $r->cost_center_id,
                    'batch_id' => $r->getAttribute('batch_id'), 'serial_nos' => $r->getAttribute('serial_nos'),
                    $link => $r->getKey(),
                    // An invoice from a delivery note also remembers the order line, so the order counts it as billed.
                    'so_detail_id' => $link === 'dn_detail_id' ? $r->getAttribute('so_detail_id') : ($link === 'so_detail_id' ? $r->getKey() : null),
                ], fn ($v) => $v !== null))->all(),
            ], $user);

            return $draft;
        });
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
                    ->first(["{$rowsTable}.item_id", "{$rowsTable}.uom_id", "{$docTable}.customer_id", "{$docTable}.company_id", "{$docTable}.docstatus", "{$docTable}.name"]);
                if (! $source || (int) $source->docstatus !== 1 || (int) $source->customer_id !== (int) ($data['customer_id'] ?? 0) || (int) $source->company_id !== (int) ($data['company_id'] ?? 0)) {
                    $errors["items.{$i}.item_id"] = __('Row :n: this line comes from a document that isn\'t a submitted one of this customer. Make it again from the order or delivery.', ['n' => $i + 1]);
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
        return bcsub((string) $row->qty, (string) ($row->{$doneColumn} ?? '0'), 6);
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
                $done = bcadd((string) $source->{$doneColumn}, bcmul((string) $row->qty, (string) $sign, 6), 6);
                if ($sign > 0 && bccomp($done, (string) $source->qty, 6) > 0) {
                    throw ValidationException::withMessages(['items' => __('Row :n: :item would be more than the :qty on the order or delivery (:done already done).', [
                        'n' => $row->idx, 'item' => $row->item_name, 'qty' => rtrim(rtrim((string) $source->qty, '0'), '.'), 'done' => rtrim(rtrim((string) $source->{$doneColumn}, '0'), '.') ?: '0',
                    ])]);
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
        $percent = function (string $column, bool $stockOnly) use ($rows) {
            $counted = $stockOnly ? $rows->filter(fn ($r) => DB::table('items')->where('id', $r->item_id)->value('is_stock_item')) : $rows;
            $total = $counted->reduce(fn (string $s, $r) => bcadd($s, (string) $r->qty, 6), '0');

            return bccomp($total, '0', 6) === 0 ? '100' : bcdiv(bcmul($counted->reduce(fn (string $s, $r) => bcadd($s, (string) $r->{$column}, 6), '0'), '100', 6), $total, 3);
        };

        if ($type === 'quotation') {
            $ordered = DB::table('sales_order_items')->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.parent_id')
                ->whereIn('sales_order_items.quotation_detail_id', $rows->pluck('id'))->where('sales_orders.docstatus', 1)->exists()
                || DB::table('sales_invoice_items')->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.parent_id')
                    ->whereIn('sales_invoice_items.quotation_detail_id', $rows->pluck('id'))->where('sales_invoices.docstatus', 1)->exists();
            DB::table('quotations')->where('id', $id)->update(['status' => $ordered ? 'Ordered' : 'Open']);

            return;
        }

        $billed = $percent('billed_qty', false);
        if ($type === 'delivery_note') {
            DB::table('delivery_notes')->where('id', $id)->update(['per_billed' => $billed, 'status' => bccomp($billed, '100', 3) >= 0 ? 'Completed' : 'To Bill']);

            return;
        }

        $delivered = $percent('delivered_qty', true);
        $status = match (true) {
            bccomp($delivered, '100', 3) >= 0 && bccomp($billed, '100', 3) >= 0 => 'Completed',
            bccomp($delivered, '100', 3) >= 0 => 'To Bill',
            bccomp($billed, '100', 3) >= 0 => 'To Deliver',
            default => 'To Deliver and Bill',
        };
        DB::table('sales_orders')->where('id', $id)->update(['per_delivered' => $delivered, 'per_billed' => $billed, 'status' => $status]);
    }

    public static function company(Document $document): Company
    {
        return Company::query()->findOrFail($document->company_id);
    }
}

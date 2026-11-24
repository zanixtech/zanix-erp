<?php

namespace App\Reports\Stock;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\ReportResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** What was sent through transit and hasn't been confirmed yet (spec §6.2: nothing counted twice or lost). */
class GoodsInTransitReport extends StockReport
{
    public static function key(): string
    {
        return 'goods-in-transit';
    }

    public function label(): string
    {
        return __('Goods in Transit');
    }

    public function description(): string
    {
        return __('Goods sent between warehouses that the receiving side hasn\'t confirmed yet.');
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user), $this->itemField()];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'item_id' => null];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);

        $rows = DB::table('stock_entry_details as d')
            ->join('stock_entries as e', fn ($j) => $j->on('e.id', '=', 'd.parent_id')->where('d.parent_type', 'stock_entry'))
            ->join('items', 'items.id', '=', 'd.item_id')->join('uoms', 'uoms.id', '=', 'items.stock_uom_id')
            ->join('warehouses as s', 's.id', '=', 'd.s_warehouse_id')->join('warehouses as f', 'f.id', '=', 'd.final_warehouse_id')
            ->where(['e.company_id' => $company->id, 'e.docstatus' => 1, 'e.add_to_transit' => true])
            ->whereColumn('d.received_qty', '<', 'd.transfer_qty')
            ->when(filled($filters['item_id'] ?? null), fn ($q) => $q->where('d.item_id', $filters['item_id']))
            ->orderBy('e.posting_date')->orderBy('e.id')->orderBy('d.idx')
            ->get(['e.id', 'e.name', 'e.posting_date', 'items.id as item_id', 'items.name as code', 'items.item_name', 'uoms.uom_name', 's.warehouse_name as from_name', 'f.warehouse_name as to_name', 'd.transfer_qty', 'd.received_qty']);

        $out = $rows->map(fn ($r) => [
            'posting_date' => (string) $r->posting_date, 'voucher' => $r->name, '_url' => EditDocument::getUrl(['doctype' => 'stock_entry', 'id' => $r->id]),
            'item' => $r->code.' · '.$r->item_name, 'from' => $r->from_name, 'to' => $r->to_name,
            'sent' => self::qty((string) $r->transfer_qty), 'received' => self::qty((string) $r->received_qty),
            'on_road' => self::qty(bcsub((string) $r->transfer_qty, (string) $r->received_qty, 6)).' '.$r->uom_name,
            'in_units' => $this->inUnits((int) $r->item_id, bcsub((string) $r->transfer_qty, (string) $r->received_qty, 6), $r->uom_name),
            'days' => (string) Carbon::parse($r->posting_date)->startOfDay()->diffInDays(now()->startOfDay()),
        ])->all();

        return new ReportResult(
            columns: self::withUnitsColumn([
                ['key' => 'posting_date', 'label' => __('Sent On'), 'type' => 'date'],
                ['key' => 'voucher', 'label' => __('Transfer')],
                ['key' => 'item', 'label' => __('Item')],
                ['key' => 'from', 'label' => __('From')],
                ['key' => 'to', 'label' => __('To')],
                ['key' => 'sent', 'label' => __('Sent')],
                ['key' => 'received', 'label' => __('Received')],
                ['key' => 'on_road', 'label' => __('On the Road')],
                ['key' => 'days', 'label' => __('Days')],
            ], $out, 'on_road'),
            rows: $out,
            decimals: self::decimals($company),
            subtitle: $company->name.' · '.__('As of :date', ['date' => now()->toDateString()]),
        );
    }
}

<?php

namespace App\ErpNext;

use Illuminate\Support\Facades\DB;

/**
 * The proof before a customer switches (spec §9.4): every account's balance,
 * every customer's and supplier's balance, and every item's quantity and value
 * per warehouse, in Zanix against ERPNext. Differences are listed; none means
 * the books match.
 */
class Check
{
    /** @var list<string> */
    public array $differences = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var array<string, int> what was compared */
    public array $compared = [];

    public function __construct(private readonly Source $source, private readonly Links $links) {}

    public function run(): bool
    {
        if (! $this->source->has('GL Entry')) {
            return true;
        }
        $erpCompany = $this->source->companyRow()->name;

        $this->compare('accounts', __('Account'),
            $this->source->table('GL Entry')->where(['company' => $erpCompany, 'is_cancelled' => 0])->groupBy('account')->selectRaw('account as k, sum(debit) - sum(credit) as v')->pluck('v', 'k')
                ->mapWithKeys(fn ($v, $k) => [(string) $this->links->get('Account', $k) => $v]),
            DB::table('gl_entries')->where('is_cancelled', false)->groupBy('account_id')->selectRaw('account_id as k, sum(debit) - sum(credit) as v')->pluck('v', 'k'),
            fn ($id) => DB::table('accounts')->where('id', $id)->value('account_name'), 3);

        foreach (['Customer' => 'customer', 'Supplier' => 'supplier'] as $erpType => $type) {
            $this->compare(str($type)->plural()->toString(), __(ucfirst($type)),
                $this->source->table('GL Entry')->where(['company' => $erpCompany, 'is_cancelled' => 0, 'party_type' => $erpType])->groupBy('party')
                    ->selectRaw('party as k, sum(debit) - sum(credit) as v')->pluck('v', 'k')->mapWithKeys(fn ($v, $k) => [(string) $this->links->get($erpType, $k) => $v]),
                DB::table('gl_entries')->where(['is_cancelled' => false, 'party_type' => $type])->groupBy('party_id')->selectRaw('party_id as k, sum(debit) - sum(credit) as v')->pluck('v', 'k'),
                fn ($id) => DB::table($type.'s')->where('id', $id)->value('name'), 3);
        }

        $warehouses = $this->source->table('Warehouse')->where('company', $erpCompany)->pluck('name');
        $bins = $this->source->table('Bin')->whereIn('warehouse', $warehouses)->get();
        $key = fn ($item, $warehouse) => $item.'@'.$warehouse;
        $zanix = DB::table('stock_ledger_entries')->where('is_cancelled', false)->groupBy('item_id', 'warehouse_id')
            ->selectRaw('item_id, warehouse_id, sum(actual_qty) as qty, sum(stock_value_difference) as value')->get();
        $label = fn ($k) => DB::table('items')->where('id', strtok($k, '@'))->value('name').' in '.DB::table('warehouses')->where('id', substr($k, strpos($k, '@') + 1))->value('warehouse_name');

        $this->compare('stock quantities', __('Stock'),
            $bins->mapWithKeys(fn ($b) => [$key($this->links->get('Item', $b->item_code), $this->links->get('Warehouse', $b->warehouse)) => $b->actual_qty]),
            $zanix->mapWithKeys(fn ($r) => [$key($r->item_id, $r->warehouse_id) => $r->qty]), $label, 6);
        // Values: Zanix against ERPNext's own movements, which is what came over.
        $moves = $this->source->table('Stock Ledger Entry')->where(['company' => $erpCompany, 'is_cancelled' => 0])->groupBy('item_code', 'warehouse')
            ->selectRaw('item_code, warehouse, sum(stock_value_difference) as value')->get();
        $this->compare('stock values', __('Stock value'),
            $moves->mapWithKeys(fn ($m) => [$key($this->links->get('Item', $m->item_code), $this->links->get('Warehouse', $m->warehouse)) => $m->value]),
            $zanix->mapWithKeys(fn ($r) => [$key($r->item_id, $r->warehouse_id) => $r->value]), $label, 0); // whole dinars: ERPNext rounds each movement

        // Where ERPNext disagrees with itself (its stock balance against its own movements): worth knowing, not caused by the move.
        $sums = $moves->mapWithKeys(fn ($m) => [$m->item_code.'@'.$m->warehouse => $m->value]);
        foreach ($bins as $b) {
            $sum = bcadd((string) ($sums[$b->item_code.'@'.$b->warehouse] ?? '0'), '0', 0);
            if (bccomp(bcadd((string) $b->stock_value, '0', 0), $sum, 0) !== 0) {
                $this->notes[] = __('In ERPNext already, :item in :warehouse: stock value :bin, but its movements add up to :sum', ['item' => $b->item_code, 'warehouse' => trim($b->warehouse), 'bin' => bcadd((string) $b->stock_value, '0', 0), 'sum' => $sum]);
            }
        }

        return $this->differences === [];
    }

    /**
     * @param  iterable<string, mixed>  $erp
     * @param  iterable<string, mixed>  $zanix
     */
    private function compare(string $what, string $label, iterable $erp, iterable $zanix, callable $name, int $scale): void
    {
        $erp = collect($erp);
        $zanix = collect($zanix);
        $this->compared[$what] = $erp->keys()->merge($zanix->keys())->unique()->count();

        foreach ($erp->keys()->merge($zanix->keys())->unique() as $k) {
            $a = bcadd((string) ($erp[$k] ?? '0'), '0', $scale);
            $b = bcadd((string) ($zanix[$k] ?? '0'), '0', $scale);
            if (bccomp($a, $b, $scale) !== 0) {
                $this->differences[] = __(':label :name: ERPNext :erp, Zanix :zanix', ['label' => $label, 'name' => $k === '' ? __('(not brought over)') : ($name($k) ?? $k), 'erp' => $a, 'zanix' => $b]);
            }
        }
    }
}

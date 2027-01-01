<?php

namespace App\Accounting\Taxes;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Works out taxes for document lines (spec §6.1). Each line uses its item's
 * rate for a tax when it has one (item tax template on the item, else on its
 * item group or a group above), otherwise the template's rate. Taxes marked
 * "included in price" are taken out of the line amount; the others are added.
 * Each tax total is rounded once (3 decimals), and the net total takes what
 * rounding leaves, so a price that includes tax still adds up to exactly what
 * the customer pays.
 */
class TaxCalculator
{
    /**
     * @param  list<array{item_id?: ?int, amount: string}>  $lines  line amounts as entered (quantity × rate)
     * @param  list<array{account_id: int, rate: string, description?: ?string, included_in_price?: bool}>  $taxes
     * @param  bool|null  $taxed  whether taxes apply; null: as the company's switch says (a return follows its invoice instead)
     * @return array{lines: list<array{net_amount: string, rates: array<int, string>}>, taxes: list<array{account_id: int, rate: string, description: ?string, included_in_price: bool, tax_amount: string}>, net_total: string, total_taxes: string, grand_total: string}
     */
    public function compute(Company $company, array $lines, array $taxes, ?bool $taxed = null): array
    {
        $gross = array_reduce($lines, fn (string $s, array $l) => bcadd($s, (string) $l['amount'], 3), '0');
        if (! ($taxed ?? $company->taxes_enabled) || $taxes === []) {
            return ['lines' => array_map(fn ($l) => ['net_amount' => bcadd((string) $l['amount'], '0', 3), 'rates' => []], $lines),
                'taxes' => [], 'net_total' => $gross, 'total_taxes' => '0.000', 'grand_total' => $gross];
        }

        $exact = [];      // line => unrounded net
        $rates = [];      // line => account => rate
        $sums = array_fill(0, count($taxes), '0');
        foreach ($lines as $i => $line) {
            $own = $this->itemRates($company->id, isset($line['item_id']) ? (int) $line['item_id'] : null);
            $included = '0';
            foreach ($taxes as $t => $tax) {
                $rates[$i][$tax['account_id']] = $own[$tax['account_id']] ?? (string) $tax['rate'];
                if (! empty($tax['included_in_price'])) {
                    $included = bcadd($included, $rates[$i][$tax['account_id']], 9);
                }
            }
            $exact[$i] = bcdiv(bcmul((string) $line['amount'], '100', 12), bcadd('100', $included, 9), 12);
            foreach ($taxes as $t => $tax) {
                $sums[$t] = bcadd($sums[$t], bcdiv(bcmul($exact[$i], $rates[$i][$tax['account_id']], 12), '100', 12), 12);
            }
        }

        $rows = [];
        $includedTotal = $addedTotal = '0';
        foreach ($taxes as $t => $tax) {
            $amount = self::round($sums[$t]);
            $rows[] = ['account_id' => (int) $tax['account_id'], 'rate' => (string) $tax['rate'], 'description' => $tax['description'] ?? null,
                'included_in_price' => ! empty($tax['included_in_price']), 'tax_amount' => $amount];
            ! empty($tax['included_in_price']) ? $includedTotal = bcadd($includedTotal, $amount, 3) : $addedTotal = bcadd($addedTotal, $amount, 3);
        }

        $net = bcsub($gross, $includedTotal, 3);
        // Line nets add up to the net total: the last line takes the rounding.
        $out = [];
        $left = $net;
        foreach ($lines as $i => $line) {
            $value = $i === array_key_last($lines) ? $left : self::round($exact[$i]);
            $left = bcsub($left, $value, 3);
            $out[] = ['net_amount' => $value, 'rates' => $rates[$i]];
        }

        return ['lines' => $out, 'taxes' => $rows, 'net_total' => $net, 'total_taxes' => bcadd($includedTotal, $addedTotal, 3), 'grand_total' => bcadd($gross, $addedTotal, 3)];
    }

    /** @return array<int, string> account => rate from the item's tax template, else its group's (walking up) */
    public function itemRates(int $companyId, ?int $itemId): array
    {
        if (! $itemId) {
            return [];
        }
        $item = DB::table('items')->find($itemId);
        $template = $this->templateFor('item', $itemId, $companyId);
        for ($group = $item?->item_group_id, $guard = 0; ! $template && $group && $guard < 20; $guard++) {
            $template = $this->templateFor('item_group', (int) $group, $companyId);
            $group = DB::table('item_groups')->where('id', $group)->value('parent_item_group_id');
        }
        if (! $template && $item?->variant_of_id) {
            return $this->itemRates($companyId, (int) $item->variant_of_id);
        }

        return $template
            ? DB::table('item_tax_template_rows')->where(['parent_type' => 'item_tax_template', 'parent_id' => $template])->pluck('rate', 'account_id')->map(fn ($r) => (string) $r)->all()
            : [];
    }

    private function templateFor(string $parentType, int $parentId, int $companyId): ?int
    {
        return DB::table('item_taxes')->join('item_tax_templates', 'item_tax_templates.id', '=', 'item_taxes.item_tax_template_id')
            ->where(['item_taxes.parent_type' => $parentType, 'item_taxes.parent_id' => $parentId, 'item_tax_templates.company_id' => $companyId])
            ->value('item_tax_templates.id');
    }

    public static function round(string $value): string
    {
        return bcadd($value, (str_starts_with($value, '-') ? '-' : '').'0.0005', 3);
    }
}

<?php

namespace App\Selling;

use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pricing rules and promotions (spec §6.3, like ERPNext): when a document's
 * lines are prepared, the best rule for each line gives its discount (as a %,
 * an amount off, or a fixed rate) or adds free items. A discount the user
 * typed themselves is kept; the rule's own part never needs a manager's PIN.
 */
class PricingRules
{
    private const SPECIFIC = ['Item' => 4, 'Brand' => 3, 'Item Group' => 2, 'All Items' => 1];

    /** Lines copied from an earlier document point at their source line. */
    public const SOURCES = ['quotation_detail_id' => 'quotation_items', 'so_detail_id' => 'sales_order_items', 'dn_detail_id' => 'delivery_note_items',
        'po_detail_id' => 'purchase_order_items', 'pr_detail_id' => 'purchase_receipt_items'];

    /** @var array<string, Collection> */
    private array $loaded = [];

    /** While true, no rule applies: an offline till sale is recorded at the prices the till charged (spec §6.4). */
    public static bool $paused = false;

    /** @param array{applies_to: string, company_id: int, date: string, customer_id: ?int, customer_group_id: ?int, territory_id?: ?int, supplier_id: ?int} $context */
    public function best(array $context, object $item, string $stockQty, bool $free): ?object
    {
        if (self::$paused) {
            return null;
        }

        return $this->rules($context)
            ->filter(fn ($r) => ($r->rule_type === 'Free Item') === $free)
            ->filter(fn ($r) => $r->min_qty === null || bccomp($stockQty, (string) $r->min_qty, 6) >= 0)
            ->filter(fn ($r) => match ($r->apply_on) {
                'Item' => in_array((int) $r->item_id, array_filter([(int) $item->id, (int) ($item->variant_of_id ?? 0)]), true),
                'Brand' => $item->brand_id && (int) $r->brand_id === (int) $item->brand_id,
                'Item Group' => in_array((int) $r->item_group_id, $this->groups((int) $item->item_group_id), true),
                default => true,
            })
            ->sortByDesc(fn ($r) => sprintf('%012d-%d-%012d', $r->priority + 100000000000, self::SPECIFIC[$r->apply_on] ?? 0, $r->id))
            ->first();
    }

    /**
     * Sets a line's discount from its best rule. The line's own discount is kept
     * when the user changed it; a rule that no longer fits takes its discount back.
     */
    public function applyDiscount(array $row, object $item, array $context, string $listToDocument): array
    {
        $plr = $row['price_list_rate'] ?? null;
        $rule = Decimal::is($plr) && bccomp((string) $plr, '0', 3) > 0 ? $this->best($context, $item, (string) ($row['stock_qty'] ?? '0'), false) : null;
        $fromRule = self::fromRule($row);
        $untouched = blank($row['discount_percentage'] ?? null) && blank($row['discount_amount'] ?? null) && (blank($row['rate'] ?? null) || ($plr !== null && Decimal::is($row['rate']) && Decimal::is($plr) && bccomp((string) $row['rate'], (string) $plr, 3) === 0));

        if (! $rule) {
            if ($fromRule) {
                $row['discount_percentage'] = null;
                $row['rate'] = null;
            }
            $row['pricing_rule_id'] = $row['rule_discount'] = null;

            return $row;
        }

        // The rule's amounts are per stock unit: a set of 6 takes six of them.
        $each = bcmul($listToDocument, (string) ($row['conversion_factor'] ?? '1'), 18);
        $pct = match ($rule->rule_type) {
            'Discount Amount' => bcdiv(bcmul(bcmul((string) $rule->discount_amount, $each, 9), '100', 9), (string) $plr, 9),
            'Fixed Rate' => bcdiv(bcmul(bcsub((string) $plr, bcmul((string) $rule->fixed_rate, $each, 9), 9), '100', 9), (string) $plr, 9),
            default => (string) $rule->discount_percentage,
        };
        $pct = bccomp($pct, '0', 9) < 0 ? '0' : (bccomp($pct, '100', 9) > 0 ? '100' : $pct);
        if ($untouched || $fromRule) {
            $row['discount_percentage'] = $pct;
        }
        $row['pricing_rule_id'] = $rule->id;
        $row['rule_discount'] = $pct;

        return $row;
    }

    /** Whether the line's percentage is the one its rule gave, not the user's own. */
    public static function fromRule(array $row): bool
    {
        return filled($row['pricing_rule_id'] ?? null) && Decimal::is($row['discount_percentage'] ?? null) && Decimal::is($row['rule_discount'] ?? null)
            && bccomp((string) $row['discount_percentage'], (string) $row['rule_discount'], 6) === 0;
    }

    /** Lines with the free items their rules give (lines copied from an earlier document keep theirs). */
    public function withFreeItems(array $rows, array $context): array
    {
        // A line copied from a free line of the order, delivery or quotation stays free (decided here, never by the input).
        $copied = false;
        foreach ($rows as $i => $row) {
            foreach (self::SOURCES as $field => $table) {
                if (filled($row[$field] ?? null) && ($source = DB::table($table)->where(['id' => $row[$field], 'is_free_item' => true])->first(['pricing_rule_id']))) {
                    $rows[$i] = ['is_free_item' => true, 'pricing_rule_id' => $source->pricing_rule_id, 'rate' => '0', 'discount_percentage' => null] + $row;
                    $copied = true;
                }
            }
        }
        if ($copied) {
            return $rows;
        }
        $rows = array_values(array_filter($rows, fn ($r) => empty($r['is_free_item'])));
        $items = DB::table('items')->whereIn('id', array_filter(array_column($rows, 'item_id')))->get()->keyBy('id');

        $free = [];
        foreach ($rows as $row) {
            $item = $items->get($row['item_id'] ?? null);
            if (! $item || ! Decimal::is($row['qty'] ?? null)) {
                continue;
            }
            $factor = blank($row['uom_id'] ?? null) || (int) $row['uom_id'] === (int) $item->stock_uom_id ? '1'
                : (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $item->id, 'uom_id' => $row['uom_id']])->value('conversion_factor') ?? '1');
            $stockQty = bcmul((string) $row['qty'], $factor, 6);
            $rule = $this->best($context, $item, $stockQty, true);
            if (! $rule || bccomp((string) ($rule->min_qty ?? '0'), '0', 6) <= 0 || bccomp((string) ($rule->free_qty ?? '0'), '0', 6) <= 0) {
                continue;
            }
            $times = $rule->repeat_free ? bcdiv($stockQty, (string) $rule->min_qty, 0) : '1';
            $free[] = ['item_id' => $rule->free_item_id ?: $item->id, 'qty' => bcmul($times, (string) $rule->free_qty, 6), 'rate' => '0',
                'is_free_item' => true, 'pricing_rule_id' => $rule->id, 'warehouse_id' => $row['warehouse_id'] ?? null];
        }

        return [...$rows, ...$free];
    }

    private function rules(array $context): Collection
    {
        $key = md5(json_encode($context));

        return $this->loaded[$key] ??= DB::table('pricing_rules')
            ->where(['company_id' => $context['company_id'], 'applies_to' => $context['applies_to'], 'is_enabled' => true])
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $context['date']))
            ->where(fn ($q) => $q->whereNull('valid_upto')->orWhere('valid_upto', '>=', $context['date']))
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $context['customer_id'] ?? 0))
            ->where(fn ($q) => $q->whereNull('customer_group_id')->orWhere('customer_group_id', $context['customer_group_id'] ?? 0))
            // A rule for a territory covers the zones inside it.
            ->where(fn ($q) => $q->whereNull('territory_id')->orWhereIn('territory_id', Territories::withParents(isset($context['territory_id']) ? (int) $context['territory_id'] : null)))
            ->where(fn ($q) => $q->whereNull('supplier_id')->orWhere('supplier_id', $context['supplier_id'] ?? 0))
            ->get();
    }

    /** @return list<int> the group and the groups above it */
    private function groups(int $groupId): array
    {
        $ids = [];
        while ($groupId && ! in_array($groupId, $ids, true)) {
            $ids[] = $groupId;
            $groupId = (int) DB::table('item_groups')->where('id', $groupId)->value('parent_item_group_id');
        }

        return $ids;
    }
}

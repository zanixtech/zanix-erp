<?php

namespace App\ErpNext;

use App\Accounting\AccountTypes;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The company's own chart of accounts, cost centres, fiscal years, units,
 * groups, territories, warehouses and price lists, exactly as in ERPNext. Written before
 * the standard company setup runs, the way a chart template is installed, so
 * Zanix adds none of its own defaults next to them.
 */
class CompanyStructure
{
    /** ERPNext account types Zanix knows by another name; the rest it doesn't use. */
    private const ACCOUNT_TYPES = ['Direct Income' => 'Income Account', 'Indirect Income' => 'Income Account', 'Expense Account' => 'Expense Account'];

    public function __construct(private readonly Source $source, private readonly Links $links, private readonly ImportReport $report) {}

    public function import(Company $company): void
    {
        $erp = $this->source->companyRow();

        DB::transaction(function () use ($company, $erp) {
            $company->forceFill(['abbreviation' => mb_substr((string) $erp->abbr, 0, 10), 'tax_id' => $erp->tax_id ?? null])->save();
            $this->links->put('Company', $erp->name, $company->id);

            $this->accounts($company, $erp->name);
            $this->costCenters($company, $erp->name);
            $this->defaults($company, $erp);
            $this->fiscalYears($company, $erp->name);
            $this->uoms();
            $this->tree('Item Group', 'item_groups', 'item_group_name', 'parent_item_group', 'parent_item_group_id');
            $this->tree('Customer Group', 'customer_groups', 'customer_group_name', 'parent_customer_group', 'parent_customer_group_id');
            $this->tree('Supplier Group', 'supplier_groups', 'supplier_group_name', 'parent_supplier_group', 'parent_supplier_group_id');
            $this->tree('Territory', 'territories', 'territory_name', 'parent_territory', 'parent_territory_id');
            $this->warehouses($company, $erp->name);
            $this->territoryAccounts($company);
            $this->priceLists();
            $this->brands();
        });
    }

    private function accounts(Company $company, string $erpCompany): void
    {
        foreach ($this->source->tree('Account', $erpCompany) as $a) {
            $type = self::ACCOUNT_TYPES[$a->account_type] ?? $a->account_type;
            $this->links->put('Account', $a->name, $this->insert('accounts', [
                'company_id' => $company->id,
                'account_number' => filled($a->account_number) ? trim($a->account_number) : null,
                'account_name' => trim($a->account_name),
                'parent_account_id' => $this->links->get('Account', $a->parent_account),
                'root_type' => $a->root_type,
                'account_type' => in_array($type, AccountTypes::ACCOUNT_TYPES, true) ? $type : null,
                'is_group' => (bool) $a->is_group,
                'account_currency_id' => $a->account_currency && $a->account_currency !== $this->source->companyRow()->default_currency ? $this->currency($a->account_currency) : null,
                'is_enabled' => ! $a->disabled,
            ]));
        }
        $this->report->count('Accounts', $this->source->table('Account')->where('company', $erpCompany)->count());
    }

    private function costCenters(Company $company, string $erpCompany): void
    {
        foreach ($this->source->tree('Cost Center', $erpCompany) as $c) {
            $this->links->put('Cost Center', $c->name, $this->insert('cost_centers', [
                'company_id' => $company->id, 'cost_center_name' => $c->name, 'parent_cost_center_id' => $this->links->get('Cost Center', $c->parent_cost_center),
                'is_group' => (bool) $c->is_group, 'is_enabled' => ! ($c->disabled ?? false),
            ]));
        }
        $this->report->count('Cost centres', $this->source->table('Cost Center')->where('company', $erpCompany)->count());
    }

    /** The company's default accounts, cost centre and costing, from ERPNext's company and stock settings. */
    private function defaults(Company $company, object $erp): void
    {
        $account = fn (?string $name) => $this->links->get('Account', $name);
        $byName = fn (string $root, string $name) => DB::table('accounts')->where(['company_id' => $company->id, 'root_type' => $root, 'is_group' => false])
            ->whereRaw('lower(account_name) = ?', [mb_strtolower($name)])->value('id');

        $company->forceFill(array_filter([
            'default_receivable_account_id' => $account($erp->default_receivable_account),
            'default_payable_account_id' => $account($erp->default_payable_account),
            'default_inventory_account_id' => $account($erp->default_inventory_account),
            'stock_adjustment_account_id' => $account($erp->stock_adjustment_account),
            'stock_surplus_account_id' => $account($erp->stock_adjustment_account), // ERPNext posts surpluses to stock adjustment too
            'default_cogs_account_id' => $account($erp->default_expense_account),
            'default_income_account_id' => $account($erp->default_income_account),
            'exchange_gain_account_id' => $account($erp->exchange_gain_loss_account),
            'exchange_loss_account_id' => $account($erp->exchange_gain_loss_account),
            'stock_received_not_billed_account_id' => $account($erp->stock_received_but_not_billed),
            'retained_earnings_account_id' => $byName('Equity', 'Retained Earnings'),
            'opening_stock_account_id' => $byName('Asset', 'Temporary Opening') ?? $byName('Equity', 'Opening Balance Equity'),
            'default_cost_center_id' => $this->links->get('Cost Center', $erp->cost_center),
            'stock_valuation_method' => $this->source->single('Stock Settings', 'valuation_method') === 'Moving Average' ? 'Moving Average' : 'FIFO',
            'allow_negative_stock' => (bool) $this->source->single('Stock Settings', 'allow_negative_stock'),
        ], fn ($value) => $value !== null))->save();
    }

    private function fiscalYears(Company $company, string $erpCompany): void
    {
        $shared = $this->source->has('Fiscal Year Company') ? $this->source->table('Fiscal Year Company')->pluck('company', 'parent')->all() : [];
        $mine = $this->source->has('Fiscal Year Company') ? $this->source->table('Fiscal Year Company')->where('company', $erpCompany)->pluck('parent')->all() : [];

        foreach ($this->source->table('Fiscal Year')->orderBy('year_start_date')->get() as $y) {
            if (array_key_exists($y->name, $shared) && ! in_array($y->name, $mine, true)) {
                continue; // another company's year
            }
            $this->links->put('Fiscal Year', $y->name, $this->insert('fiscal_years', [
                'company_id' => $company->id, 'year_name' => Str::limit($y->year, 140, ''), 'year_start_date' => $y->year_start_date, 'year_end_date' => $y->year_end_date,
            ]));
            $this->report->count('Fiscal years', 1);
        }
    }

    /** Only the units this company's items use; one that already exists in Zanix is reused. */
    private function uoms(): void
    {
        $used = collect([
            ...$this->source->table('Item')->pluck('stock_uom'),
            ...$this->source->table('UOM Conversion Detail')->where('parenttype', 'Item')->pluck('uom'),
            ...$this->source->table('Item Price')->pluck('uom'),
        ])->filter()->unique();

        foreach ($this->source->table('UOM')->whereIn('name', $used)->get() as $u) {
            $id = DB::table('uoms')->whereRaw('lower(uom_name) = ?', [mb_strtolower($u->name)])->value('id')
                ?? $this->insert('uoms', ['uom_name' => $u->name, 'must_be_whole_number' => (bool) $u->must_be_whole_number, 'is_enabled' => true]);
            $this->links->put('UOM', $u->name, (int) $id);
            $this->report->count('Units', 1);
        }
    }

    private function tree(string $doctype, string $table, string $nameColumn, string $erpParent, string $parentColumn): void
    {
        foreach ($this->source->tree($doctype) as $row) {
            $this->links->put($doctype, $row->name, $this->insert($table, [
                $nameColumn => $row->name, $parentColumn => $this->links->get($doctype, $row->{$erpParent}), 'is_group' => (bool) $row->is_group,
            ]));
            $this->report->count(Str::plural($doctype), 1);
        }
    }

    /**
     * The accounts each territory posts to, from the "Territories Account" doctype some
     * customers' ERPNext has (NLD): receivable, sales, cost of goods, discount, warehouse
     * and usual discount. Its cash account has no place in Zanix yet and is listed.
     */
    private function territoryAccounts(Company $company): void
    {
        if (! $this->source->has('Territories Account')) {
            return;
        }
        foreach ($this->source->table('Territories Account')->orderBy('name')->get() as $t) {
            $territory = $this->links->get('Territory', $t->territory);
            if (! $territory) {
                continue;
            }
            $account = fn (?string $name) => $this->links->get('Account', $name);
            $this->insert('territory_accounts', [
                'parent_type' => 'territory', 'parent_id' => $territory, 'parent_field' => 'accounts', 'idx' => 1, 'company_id' => $company->id,
                'receivable_account_id' => $account($t->deboers ?? null), 'income_account_id' => $account($t->income_accounts ?? null),
                'cogs_account_id' => $account($t->express_accounts ?? null), 'discount_account_id' => $account($t->discount_accounts ?? null),
                'warehouse_id' => $this->links->get('Warehouse', $t->warehouse ?? null),
                'discount_percentage' => (float) ($t->discount_percentage ?? 0) > 0 ? $t->discount_percentage : null,
                'discount_amount' => (float) ($t->discount_amount ?? 0) > 0 ? Masters::amount($t->discount_amount) : null,
            ]);
            if (filled($t->cash__bank_account ?? null)) {
                $this->report->skip(__('Territory cash account (Zanix uses payment methods for this; choose one on the invoice)'), $t->territory.' → '.$t->cash__bank_account);
            }
            $this->report->count(__('Territory accounts'));
        }
    }

    private function warehouses(Company $company, string $erpCompany): void
    {
        foreach ($this->source->tree('Warehouse', $erpCompany) as $w) {
            $this->links->put('Warehouse', $w->name, $this->insert('warehouses', [
                'warehouse_name' => trim($w->name), 'company_id' => $company->id, 'parent_warehouse_id' => $this->links->get('Warehouse', $w->parent_warehouse),
                'is_group' => (bool) $w->is_group, 'is_transit' => ($w->warehouse_type ?? null) === 'Transit', 'is_enabled' => ! $w->disabled,
            ]));
            $this->report->count('Warehouses', 1);
        }
    }

    private function priceLists(): void
    {
        foreach ($this->source->table('Price List')->orderBy('creation')->get() as $p) {
            $this->links->put('Price List', $p->name, $this->insert('price_lists', [
                'price_list_name' => $p->name, 'currency_id' => $this->currency($p->currency), 'selling' => (bool) $p->selling, 'buying' => (bool) $p->buying, 'is_enabled' => (bool) $p->enabled,
            ]));
            $this->report->count('Price lists', 1);
        }
    }

    private function brands(): void
    {
        foreach ($this->source->table('Brand')->get() as $b) {
            $this->links->put('Brand', $b->name, $this->insert('brands', ['brand_name' => $b->name]));
            $this->report->count('Brands', 1);
        }
    }

    /** A currency by code, switched on for the company. */
    private function currency(string $code): int
    {
        $id = (int) DB::table('currencies')->where('code', $code)->value('id');
        DB::table('currencies')->where('id', $id)->update(['is_enabled' => true]);

        return $id;
    }

    private function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }
}

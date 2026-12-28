<?php

namespace App\ErpNext;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payment methods, sales persons, items (with barcodes and units), prices,
 * customers, suppliers and batches. Each one goes through DocumentService,
 * so it passes the same checks as one typed into its form; ERPNext's IDs are
 * kept (item codes, CUST-…, SUP-…). A record already brought over is skipped,
 * so a run can be repeated after fixing what it reported.
 */
class Masters
{
    public function __construct(
        private readonly Source $source,
        private readonly Links $links,
        private readonly ImportReport $report,
        private readonly DocumentService $documents,
    ) {}

    public function import(Company $company, User $admin): void
    {
        $this->paymentMethods($company, $admin);
        $this->territoryCash($company);
        $this->salesPersons($admin);
        $this->items($admin);
        $this->itemPrices($admin);
        $this->customers($company, $admin);
        $this->suppliers($admin);
        $this->batches($admin);
    }

    private function paymentMethods(Company $company, User $admin): void
    {
        $accounts = $this->source->table('Mode of Payment Account')->where('company', $this->source->companyRow()->name)->pluck('default_account', 'parent');
        foreach ($this->source->table('Mode of Payment')->orderBy('creation')->get() as $m) {
            $account = $this->links->get('Account', $accounts[$m->name] ?? null);
            if (! $account) {
                $this->report->skip(__('Payment method without an account for this company in ERPNext (add it in Zanix when needed)'), $m->name);

                continue;
            }
            $this->create('Mode of Payment', $m->name, 'payment_method', ['method_name' => $m->name, 'account_id' => $account, 'company_id' => $company->id, 'is_enabled' => (bool) $m->enabled], $admin, 'Payment methods');
        }
    }

    /**
     * A territory's cash account (NLD's "Territories Account") becomes its cash payment
     * method: the company's method on that account, or a new one named after the account.
     */
    private function territoryCash(Company $company): void
    {
        if (! $this->source->has('Territories Account')) {
            return;
        }
        foreach ($this->source->table('Territories Account')->whereNotNull('cash__bank_account')->where('cash__bank_account', '!=', '')->get() as $t) {
            $territory = $this->links->get('Territory', $t->territory);
            $account = $this->links->get('Account', $t->cash__bank_account);
            if (! $territory || ! $account) {
                continue;
            }
            $method = DB::table('payment_methods')->where(['company_id' => $company->id, 'account_id' => $account])->orderBy('id')->value('id')
                ?? DB::table('payment_methods')->insertGetId(['company_id' => $company->id, 'method_name' => DB::table('accounts')->where('id', $account)->value('account_name'),
                    'account_id' => $account, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('territory_accounts')->where(['parent_type' => 'territory', 'parent_id' => $territory, 'company_id' => $company->id])->update(['payment_method_id' => $method]);
        }
    }

    private function salesPersons(User $admin): void
    {
        foreach ($this->source->table('Sales Person')->where('is_group', 0)->orderBy('lft')->get() as $p) {
            $this->create('Sales Person', $p->name, 'sales_person', [
                'person_name' => trim($p->sales_person_name ?: $p->name), 'commission_rate' => (float) ($p->commission_rate ?? 0) ?: null, 'is_enabled' => (bool) ($p->enabled ?? true),
            ], $admin, 'Sales persons');
        }
    }

    private function items(User $admin): void
    {
        $barcodes = $this->source->table('Item Barcode')->where('parenttype', 'Item')->orderBy('idx')->get()->groupBy('parent');
        $units = $this->source->table('UOM Conversion Detail')->where('parenttype', 'Item')->orderBy('idx')->get()->groupBy('parent');
        $seen = [];

        // Templates before their variants, so a variant can name its template.
        foreach ($this->source->table('Item')->orderByRaw("coalesce(variant_of, '') <> ''")->orderBy('creation')->get() as $i) {
            $this->create('Item', $i->name, 'item', [
                'name' => $i->name,
                'item_name' => trim($i->item_name ?: $i->name),
                'item_group_id' => $this->links->get('Item Group', $i->item_group),
                'brand_id' => $this->links->get('Brand', $i->brand),
                'stock_uom_id' => $this->links->get('UOM', $i->stock_uom),
                'is_stock_item' => (bool) $i->is_stock_item,
                'valuation_method' => in_array($i->valuation_method, ['FIFO', 'Moving Average'], true) ? $i->valuation_method : null,
                'has_variants' => (bool) $i->has_variants,
                'variant_of_id' => $this->links->get('Item', $i->variant_of),
                'has_batch_no' => (bool) $i->has_batch_no,
                'has_serial_no' => (bool) $i->has_serial_no,
                'is_enabled' => ! $i->disabled,
                'description' => $this->description($i->description, $i->item_name),
                // A barcode belongs to one item: a repeated one stays with the first item that has it.
                'barcodes' => collect($barcodes[$i->name] ?? [])->filter(function ($b) use (&$seen, $i) {
                    $code = trim((string) $b->barcode);
                    if ($code === '' || isset($seen[$code])) {
                        $code === '' || $this->report->skip(__('Barcode already used by another item'), "{$code} ({$i->name}, kept on {$seen[$code]})");

                        return false;
                    }
                    $seen[$code] = $i->name;

                    return true;
                })->map(fn ($b) => ['barcode' => trim($b->barcode), 'uom_id' => $this->barcodeUnit($b, $i, $units[$i->name] ?? []), 'barcode_type' => match ($b->barcode_type) {
                    'EAN', 'EAN-13', 'EAN-8' => 'EAN', 'UPC', 'UPC-A' => 'UPC', 'CODE-128', 'Code 128' => 'Code 128', default => null,
                }])->values()->all(),
                'uoms' => collect($units[$i->name] ?? [])->filter(function ($u) use ($i) {
                    if ((float) $u->conversion_factor <= 0) {
                        $this->report->skip(__('Unit with a conversion factor of 0 (fix it on the item in Zanix)'), "{$i->name}: {$u->uom}");

                        return false;
                    }

                    return $u->uom !== $i->stock_uom && $this->links->get('UOM', $u->uom);
                })
                    ->map(fn ($u) => ['uom_id' => $this->links->get('UOM', $u->uom), 'conversion_factor' => rtrim(rtrim((string) $u->conversion_factor, '0'), '.')])->values()->all(),
            ], $admin, 'Items');
        }
    }

    /** The unit a barcode is for (ERPNext's Item Barcode has one since v13), when the item has it. */
    private function barcodeUnit(object $barcode, object $item, iterable $units): ?int
    {
        $uom = $barcode->uom ?? null;
        if (blank($uom) || $uom === $item->stock_uom || ! collect($units)->contains(fn ($u) => $u->uom === $uom && (float) $u->conversion_factor > 0)) {
            return null;
        }

        return $this->links->get('UOM', $uom);
    }

    private function itemPrices(User $admin): void
    {
        foreach ($this->source->table('Item Price')->orderBy('creation')->get() as $p) {
            if (filled($p->customer ?? null) || filled($p->supplier ?? null) || filled($p->batch_no ?? null)) {
                $this->report->skip(__('Price for one customer, supplier or batch (Zanix uses pricing rules for these)'), "{$p->item_code} in {$p->price_list}");

                continue;
            }
            $item = $this->links->get('Item', $p->item_code);
            $stockUom = $item ? DB::table('items')->where('id', $item)->value('stock_uom_id') : null;
            $uom = $this->links->get('UOM', $p->uom);
            $this->create('Item Price', $p->name, 'item_price', [
                'item_id' => $item, 'price_list_id' => $this->links->get('Price List', $p->price_list), 'price_list_rate' => self::amount($p->price_list_rate),
                'uom_id' => $uom && $uom !== (int) $stockUom ? $uom : null, 'valid_from' => $p->valid_from,
            ], $admin, 'Item prices');
        }
    }

    private function customers(Company $company, User $admin): void
    {
        $fallback = $this->links->get('Customer Group', $this->source->single('Selling Settings', 'customer_group'))
            ?? DB::table('customer_groups')->where('is_group', false)->orderBy('id')->value('id');

        // Each customer's own receivable account in this company (ERPNext's Party Account).
        $accounts = $this->source->has('Party Account')
            ? $this->source->table('Party Account')->where(['parenttype' => 'Customer', 'company' => $this->source->companyRow()->name])->pluck('account', 'parent') : collect();

        // Their usual salesperson: the first of their Sales Team, the one with the largest share.
        $teams = $this->source->has('Sales Team')
            ? $this->source->table('Sales Team')->where('parenttype', 'Customer')->orderByDesc('allocated_percentage')->orderBy('idx')->get(['parent', 'sales_person'])->groupBy('parent') : collect();

        foreach ($this->source->table('Customer')->orderBy('creation')->get() as $c) {
            $receivable = $this->links->get('Account', $accounts->get($c->name));
            $this->create('Customer', $c->name, 'customer', [
                'name' => $c->name,
                'customer_name' => trim($c->customer_name ?: $c->name),
                'customer_group_id' => $this->links->get('Customer Group', $c->customer_group) ?? $fallback,
                'territory_id' => $this->links->get('Territory', $c->territory ?? null),
                'sales_person_id' => $this->links->get('Sales Person', $teams->get($c->name)?->first()?->sales_person),
                'party_type' => $c->customer_type === 'Individual' ? 'Individual' : 'Company',
            ] + $this->contact($c) + [
                'default_price_list_id' => $this->links->get('Price List', $c->default_price_list),
                'is_enabled' => ! $c->disabled,
                'accounts' => $receivable ? [['company_id' => $company->id, 'receivable_account_id' => $receivable]] : [],
            ], $admin, 'Customers');
        }
    }

    private function suppliers(User $admin): void
    {
        $fallback = $this->links->get('Supplier Group', $this->source->single('Buying Settings', 'supplier_group'))
            ?? DB::table('supplier_groups')->where('is_group', false)->orderBy('id')->value('id');

        foreach ($this->source->table('Supplier')->orderBy('creation')->get() as $s) {
            $currency = $s->default_currency && $s->default_currency !== $this->source->companyRow()->default_currency
                ? DB::table('currencies')->where('code', $s->default_currency)->value('id') : null;
            $this->create('Supplier', $s->name, 'supplier', [
                'name' => $s->name,
                'supplier_name' => trim($s->supplier_name ?: $s->name),
                'supplier_group_id' => $this->links->get('Supplier Group', $s->supplier_group) ?? $fallback,
                'party_type' => $s->supplier_type === 'Individual' ? 'Individual' : 'Company',
            ] + $this->contact($s) + [
                'default_price_list_id' => $this->links->get('Price List', $s->default_price_list),
                'default_currency_id' => $currency,
                'is_enabled' => ! $s->disabled,
            ], $admin, 'Suppliers');
        }
    }

    /** Batches of items that still keep them; old batches of items that stopped are left out. */
    private function batches(User $admin): void
    {
        $tracked = $this->source->table('Item')->where('has_batch_no', 1)->pluck('name')->all();
        $left = $this->source->table('Batch')->whereNotIn('item', $tracked)->count();
        if ($left) {
            $this->report->skip(__('Batches of items that no longer keep batches'), trans_choice(':count batch|:count batches', $left));
        }

        foreach ($this->source->table('Batch')->whereIn('item', $tracked)->orderBy('creation')->get() as $b) {
            $this->create('Batch', $b->name, 'batch', [
                'batch_no' => $b->batch_id ?: $b->name, 'item_id' => $this->links->get('Item', $b->item),
                'manufacturing_date' => $b->manufacturing_date, 'expiry_date' => $b->expiry_date, 'is_enabled' => ! $b->disabled,
            ], $admin, 'Batches');
        }
    }

    /** ERPNext keeps amounts with 9 decimals; Zanix with 3 (spec §6.1), rounded half up on the string. */
    public static function amount(mixed $value): string
    {
        $value = (string) ($value ?? '0');
        $sign = str_starts_with($value, '-') ? '-' : '';

        return bcadd($value, $sign.'0.0005', 3);
    }

    /**
     * Tax ID, phone, email and address. ERPNext often keeps the phone and email on the party's
     * address rather than on the party, so those are used when the party has none.
     *
     * @return array{tax_id: ?string, phone: ?string, email: ?string, address: ?string}
     */
    private function contact(object $party): array
    {
        $linked = $this->source->has('Dynamic Link') ? $this->source->table('Address as a')->join('tabDynamic Link as l', 'l.parent', '=', 'a.name')
            ->where(['l.parenttype' => 'Address', 'l.link_name' => $party->name])->orderByDesc('a.is_primary_address')
            ->first(['a.address_line1', 'a.address_line2', 'a.city', 'a.state', 'a.phone', 'a.email_id']) : null;
        $email = fn (?string $value) => filter_var(trim((string) $value), FILTER_VALIDATE_EMAIL) ?: null;
        $phone = fn (?string $value) => filled($value) ? mb_substr(trim($value), 0, 40) : null;

        return [
            'tax_id' => filled($party->tax_id ?? null) ? mb_substr(trim($party->tax_id), 0, 40) : null,
            'phone' => $phone($party->mobile_no ?? null) ?? $phone($linked?->phone),
            'email' => $email($party->email_id ?? null) ?? $email($linked?->email_id),
            'address' => $this->plain($party->primary_address ?? null)
                ?? ($linked ? $this->plain(implode("\n", array_filter([$linked->address_line1, $linked->address_line2, $linked->city, $linked->state]))) : null),
        ];
    }

    /** ERPNext keeps descriptions and addresses as HTML: plain text, and nothing when it only repeats the name. */
    private function description(?string $html, ?string $name): ?string
    {
        $text = $this->plain($html);

        return $text && $text !== trim((string) $name) ? $text : null;
    }

    private function plain(?string $html): ?string
    {
        $text = trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</(p|div)>~i', "\n", (string) $html)), ENT_QUOTES | ENT_HTML5));
        $text = preg_replace("/[ \t]+/", ' ', preg_replace("/\n\s*\n+/", "\n", $text));

        return $text !== '' ? $text : null;
    }

    /** One record through DocumentService; a refusal is reported with Zanix's own message, and the run goes on. */
    private function create(string $erpDoctype, string $erpName, string $doctype, array $data, User $admin, string $label): void
    {
        if ($this->links->has($erpDoctype, $erpName)) {
            return;
        }

        try {
            $document = $this->documents->create(DocType::named($doctype), $data, $admin);
            $this->links->put($erpDoctype, $erpName, (int) $document->getKey());
            $this->report->count($label);
        } catch (ValidationException $e) {
            $this->report->skip(__(':what refused by Zanix', ['what' => $label]), $erpName.': '.collect($e->errors())->flatten()->first());
        }
    }
}

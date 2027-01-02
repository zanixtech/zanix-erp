<?php

namespace App\ErpNext;

use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every submitted document (spec §9.4: history), copied as it was: sales and
 * purchase invoices and their returns, payments, journal entries, stock
 * entries, stock counts and year closings, with their rows, taxes and payment
 * schedules. Their accounting and stock entries are ERPNext's own (Ledgers),
 * not posted again by Zanix's rules, so every balance and report matches
 * ERPNext exactly. Drafts and cancelled documents stay behind (cancelled ones
 * and their reversals add up to nothing).
 */
class History
{
    private const CHUNK = 100;

    /** The columns read from each child table (ERPNext's are very wide). */
    private const COLUMNS = [
        'Sales Invoice Item' => ['item_code', 'item_name', 'qty', 'uom', 'conversion_factor', 'stock_qty', 'price_list_rate', 'discount_percentage', 'rate', 'amount', 'net_amount', 'income_account', 'expense_account', 'distributed_discount_amount', 'warehouse', 'batch_no', 'serial_no', 'cost_center', 'is_free_item'],
        'Purchase Invoice Item' => ['item_code', 'item_name', 'qty', 'uom', 'conversion_factor', 'stock_qty', 'price_list_rate', 'discount_percentage', 'rate', 'amount', 'net_amount', 'expense_account', 'warehouse', 'batch_no', 'serial_no', 'cost_center', 'is_free_item'],
        'Sales Team' => ['sales_person', 'allocated_percentage'],
        'Sales Taxes and Charges' => ['account_head', 'rate', 'description', 'included_in_print_rate', 'tax_amount'],
        'Purchase Taxes and Charges' => ['account_head', 'rate', 'description', 'included_in_print_rate', 'tax_amount'],
        'Payment Schedule' => ['due_date', 'invoice_portion', 'payment_amount', 'outstanding'],
        'Payment Entry Reference' => ['reference_doctype', 'reference_name', 'allocated_amount', 'outstanding_amount', 'exchange_rate'],
        'Journal Entry Account' => ['account', 'cost_center', 'debit_in_account_currency', 'credit_in_account_currency', 'exchange_rate', 'debit', 'credit', 'user_remark'],
        'Stock Entry Detail' => ['item_code', 's_warehouse', 't_warehouse', 'qty', 'uom', 'conversion_factor', 'transfer_qty', 'basic_rate', 'amount', 'expense_account', 'cost_center', 'batch_no', 'serial_no'],
        'Stock Reconciliation Item' => ['item_code', 'warehouse', 'qty', 'valuation_rate', 'current_qty', 'current_valuation_rate', 'amount_difference'],
    ];

    private int $companyId;

    private string $erpCompany;

    /** @var array<int, int> account id => payment method id, for payments from accounts with no method in ERPNext */
    private array $methods = [];

    /** @var array<string, array<int, true>> invoices brought over by an earlier run, by table */
    private array $earlier = [];

    /** @var array<string, array<int, string>> what this run's payments and returns settle on those invoices, by table and id */
    private array $settled = [];

    public function __construct(private readonly Source $source, private readonly Links $links, private readonly ImportReport $report) {}

    public function import(Company $company): void
    {
        $this->companyId = $company->id;
        $this->erpCompany = $this->source->companyRow()->name;
        foreach (['Sales Invoice' => 'sales_invoices', 'Purchase Invoice' => 'purchase_invoices'] as $doctype => $table) {
            $this->earlier[$table] = array_fill_keys(DB::table('erpnext_links')->where('doctype', $doctype)->pluck('zanix_id')->map(fn ($id) => (int) $id)->all(), true);
        }

        $this->invoices('Sales Invoice', 'sales', 'customer', 'Sales Taxes and Charges', 'income_account');
        $this->invoices('Purchase Invoice', 'purchase', 'supplier', 'Purchase Taxes and Charges', 'expense_account');
        $this->payments();
        $this->journals();
        $this->stockEntries();
        $this->stockCounts();
        $this->yearClosings();
        $this->settleEarlier();
        $this->leftBehind();
    }

    /**
     * Run again later, an invoice brought over before still says what it owed then. The payments and
     * returns brought over now settle it, as they did in ERPNext: what it owes, its status and its instalments.
     */
    private function settle(string $table, ?int $id, mixed $amount): void
    {
        if ($id && isset($this->earlier[$table][$id]) && bccomp((string) $amount, '0', 3) > 0) {
            $this->settled[$table][$id] = bcadd($this->settled[$table][$id] ?? '0', Masters::amount($amount), 3);
        }
    }

    private function settleEarlier(): void
    {
        foreach ($this->settled as $table => $amounts) {
            $type = $table === 'sales_invoices' ? 'sales_invoice' : 'purchase_invoice';
            DB::transaction(function () use ($table, $type, $amounts) {
                foreach ($amounts as $id => $amount) {
                    $invoice = DB::table($table)->where('id', $id)->lockForUpdate()->first();
                    if (! $invoice || (int) $invoice->docstatus !== 1) {
                        continue;
                    }
                    $left = bcsub((string) $invoice->outstanding_amount, $amount, 3);
                    $left = bccomp($left, '0', 3) < 0 ? '0.000' : $left;
                    DB::table($table)->where('id', $id)->update(['outstanding_amount' => $left, 'status' => $this->status($left, $invoice->grand_total), 'updated_at' => now()]);

                    // The earliest instalments are paid first.
                    $paid = $amount;
                    foreach (DB::table('payment_schedules')->where(['parent_type' => $type, 'parent_id' => $id])->orderBy('due_date')->orderBy('idx')->get() as $row) {
                        if (bccomp($paid, '0', 3) <= 0) {
                            break;
                        }
                        $take = bccomp((string) $row->outstanding, $paid, 3) < 0 ? (string) $row->outstanding : $paid;
                        DB::table('payment_schedules')->where('id', $row->id)->update(['outstanding' => bcsub((string) $row->outstanding, $take, 3)]);
                        $paid = bcsub($paid, $take, 3);
                    }
                }
            });
        }
    }

    /** Sales or purchase invoices, and their returns (ERPNext keeps both as invoices; Zanix has return documents). */
    private function invoices(string $doctype, string $kind, string $party, string $taxDoctype, string $accountField): void
    {
        $this->documents($doctype, function (Collection $rows) use ($doctype, $kind, $party, $taxDoctype, $accountField) {
            $items = $this->children($doctype.' Item', $rows);
            $taxes = $this->children($taxDoctype, $rows);
            $schedules = $this->children('Payment Schedule', $rows);
            $teams = $kind === 'sales' && $this->source->has('Sales Team') ? $this->children('Sales Team', $rows) : collect();

            foreach ($rows as $r) {
                $return = (bool) $r->is_return;
                $zanix = $return ? "{$kind}_return" : "{$kind}_invoice";
                $grand = (float) ($r->rounded_total ?? 0) != 0 && ! ($r->disable_rounded_total ?? false) ? $r->rounded_total : $r->grand_total;
                $baseGrand = (float) ($r->base_rounded_total ?? 0) != 0 && ! ($r->disable_rounded_total ?? false) ? $r->base_rounded_total : $r->base_grand_total;
                $common = [
                    'name' => $r->name, 'company_id' => $this->companyId, "{$party}_id" => $this->links->get(ucfirst($party), $r->{$party}),
                    'posting_date' => $r->posting_date, 'currency_id' => $this->currency($r->currency), 'conversion_rate' => $r->conversion_rate ?: 1,
                    'price_list_id' => $this->links->get('Price List', $kind === 'sales' ? $r->selling_price_list : $r->buying_price_list),
                    'update_stock' => (bool) $r->update_stock, 'set_warehouse_id' => $this->links->get('Warehouse', $r->set_warehouse ?? null),
                    'cost_center_id' => $this->links->get('Cost Center', $r->cost_center ?? null),
                    'total_qty' => $this->abs($r->total_qty), 'total' => $this->abs($r->total), 'net_total' => $this->abs($r->net_total),
                    'total_taxes' => $this->abs($r->total_taxes_and_charges), 'grand_total' => $this->abs($grand), 'base_grand_total' => $this->abs($baseGrand),
                    'remarks' => $this->text($r->remarks), 'docstatus' => 1, 'created_at' => $r->creation, 'updated_at' => $r->modified,
                ] + ($kind === 'sales' ? [
                    'territory_id' => $this->links->get('Territory', $r->territory ?? null),
                    // The account it was posted to, and where its discount was booked (ERPNext's discount accounting).
                    'receivable_account_id' => $this->links->get('Account', $r->debit_to ?? null),
                    'discount_account_id' => $this->links->get('Account', $r->additional_discount_account ?? null),
                ] : []);
                if ($return) {
                    $applied = bcsub($this->abs($grand), $this->abs($r->outstanding_amount), 3);
                    $against = $this->links->get($doctype, $r->return_against);
                    $id = $this->insert("{$kind}_returns", $common + [
                        'return_against_id' => $against, 'without_receipt' => ! $against,
                        'refund_mode' => ($r->is_pos ?? false) ? 'Refund' : 'Credit on account', // a till return paid the money back
                        'applied_to_invoice' => $r->return_against ? $applied : '0', 'status' => 'Submitted',
                    ] + ($kind === 'sales' && ($r->is_pos ?? false) ? ['refunded_amount' => bcsub($this->abs($grand), $r->return_against ? $applied : '0', 3)] : []));
                    $this->links->put($doctype.' Return', $r->name, $id);
                    $this->settle("{$kind}_invoices", $against, $r->return_against ? $applied : 0);
                } else {
                    $id = $this->insert("{$kind}_invoices", $common + ($kind === 'sales' ? [
                        // Its salesperson (the largest share of its Sales Team) and ERPNext's commission.
                        'sales_person_id' => $this->links->get('Sales Person', $teams->get($r->name)?->sortByDesc('allocated_percentage')->first()?->sales_person),
                        'commission_rate' => (float) ($r->commission_rate ?? 0) != 0 ? $r->commission_rate : null,
                        'total_commission' => $this->abs($r->total_commission ?? 0),
                        'discount_amount' => (float) ($r->discount_amount ?? 0) != 0 ? $this->abs($r->discount_amount) : null,
                        'additional_discount_percentage' => (float) ($r->additional_discount_percentage ?? 0) != 0 ? $r->additional_discount_percentage : null,
                    ] : []) + [
                        'due_date' => $r->due_date, 'outstanding_amount' => Masters::amount($r->outstanding_amount), 'withholding_amount' => '0',
                        'status' => $this->status($r->outstanding_amount, $grand),
                    ] + ($kind === 'purchase' ? ['bill_no' => $r->bill_no, 'bill_date' => $r->bill_date] : ['pos_paid_amount' => ($r->is_pos ?? false) ? Masters::amount($r->paid_amount) : null]));
                    $this->links->put($doctype, $r->name, $id);
                }

                $this->rows($zanix, $id, 'items', ($items[$r->name] ?? collect())->map(fn ($i) => [
                    'item_id' => $this->links->get('Item', $i->item_code), 'item_name' => mb_substr((string) $i->item_name, 0, 140),
                    'qty' => $this->abs($i->qty, 6), 'uom_id' => $this->links->get('UOM', $i->uom), 'conversion_factor' => $i->conversion_factor, 'stock_qty' => $this->abs($i->stock_qty, 6),
                    'price_list_rate' => Masters::amount($i->price_list_rate), 'discount_percentage' => $i->discount_percentage, 'rate' => Masters::amount($i->rate),
                    'amount' => $this->abs($i->amount), 'net_amount' => $this->abs($i->net_amount),
                    ($return ? 'account_id' : ($kind === 'sales' ? 'income_account_id' : 'expense_account_id')) => $this->links->get('Account', $i->{$accountField}),
                    'warehouse_id' => $this->links->get('Warehouse', $i->warehouse), 'batch_id' => $this->links->get('Batch', $i->batch_no ?? null),
                    'serial_nos' => $i->serial_no ?? null, 'cost_center_id' => $this->links->get('Cost Center', $i->cost_center), 'is_free_item' => (bool) ($i->is_free_item ?? false),
                ] + ($kind === 'sales' ? [
                    'expense_account_id' => $this->links->get('Account', $i->expense_account ?? null),
                    'distributed_discount_amount' => (float) ($i->distributed_discount_amount ?? 0) != 0 ? $this->abs($i->distributed_discount_amount) : null,
                ] : [])));
                $this->rows($zanix, $id, 'taxes', ($taxes[$r->name] ?? collect())->map(fn ($t) => [
                    'account_id' => $this->links->get('Account', $t->account_head), 'rate' => $t->rate, 'description' => mb_substr((string) $t->description, 0, 255),
                    'included_in_price' => (bool) ($t->included_in_print_rate ?? false), 'tax_amount' => $this->abs($t->tax_amount),
                ]));
                if (! $return) {
                    $this->rows($zanix, $id, 'payment_schedule', ($schedules[$r->name] ?? collect())->map(fn ($s) => [
                        'due_date' => $s->due_date, 'invoice_portion' => $s->invoice_portion, 'payment_amount' => Masters::amount($s->payment_amount), 'outstanding' => Masters::amount($s->outstanding),
                    ]));
                }
                $this->report->count($return ? __(':doctype returns', ['doctype' => $doctype]) : $doctype.'s');
            }
        });
    }

    private function payments(): void
    {
        $this->documents('Payment Entry', function (Collection $rows) {
            $references = $this->children('Payment Entry Reference', $rows);
            foreach ($rows as $p) {
                $receive = $p->payment_type === 'Receive';
                $account = $this->links->get('Account', $receive ? $p->paid_to : $p->paid_from);
                $amount = $receive ? $p->received_amount : $p->paid_amount;
                $base = $receive ? $p->base_received_amount : $p->base_paid_amount;
                $id = $this->insert('payment_entries', [
                    'name' => $p->name, 'company_id' => $this->companyId, 'payment_type' => $receive ? 'Receive' : 'Pay',
                    'customer_id' => $p->party_type === 'Customer' ? $this->links->get('Customer', $p->party) : null,
                    'supplier_id' => $p->party_type === 'Supplier' ? $this->links->get('Supplier', $p->party) : null,
                    'posting_date' => $p->posting_date, 'reference_no' => $p->reference_no ? mb_substr($p->reference_no, 0, 140) : null, 'reference_date' => $p->reference_date,
                    'total_paid' => Masters::amount($base), 'withholding_amount' => '0', 'total_allocated' => Masters::amount($p->total_allocated_amount),
                    'unallocated_amount' => Masters::amount($p->unallocated_amount), 'exchange_difference' => Masters::amount($p->difference_amount ?? 0),
                    'remarks' => $this->text($p->remarks), 'docstatus' => 1, 'created_at' => $p->creation, 'updated_at' => $p->modified,
                ]);
                $this->links->put('Payment Entry', $p->name, $id);
                $this->rows('payment_entry', $id, 'lines', collect([[
                    'payment_method_id' => $this->method($account, $p->mode_of_payment), 'amount' => Masters::amount($amount),
                    'currency_id' => $this->currency($receive ? $p->paid_to_account_currency : $p->paid_from_account_currency),
                    'exchange_rate' => $receive ? $p->target_exchange_rate : $p->source_exchange_rate, 'base_amount' => Masters::amount($base), 'fee' => '0', 'base_fee' => '0',
                ]]));
                $this->rows('payment_entry', $id, 'references', ($references[$p->name] ?? collect())->map(function ($ref) {
                    [$type, $refId] = $this->voucher($ref->reference_doctype, $ref->reference_name);
                    in_array($type, ['sales_invoice', 'purchase_invoice'], true) && $this->settle($type.'s', $refId, $ref->allocated_amount);

                    return [
                        'reference_type' => $type ?? $ref->reference_doctype, 'reference_name' => $ref->reference_name, 'reference_id' => $refId,
                        'outstanding' => Masters::amount($ref->outstanding_amount), 'allocated_amount' => Masters::amount($ref->allocated_amount),
                        'invoice_rate' => $ref->exchange_rate ?: 1, 'base_allocated' => Masters::amount(bcmul((string) $ref->allocated_amount, (string) ($ref->exchange_rate ?: 1), 9)),
                    ];
                }));
                $this->report->count(__('Payments'));
            }
        });
    }

    private function journals(): void
    {
        $this->documents('Journal Entry', function (Collection $rows) {
            $accounts = $this->children('Journal Entry Account', $rows);
            foreach ($rows as $j) {
                $id = $this->insert('journal_entries', [
                    'name' => $j->name, 'company_id' => $this->companyId, 'posting_date' => $j->posting_date,
                    'entry_type' => in_array($j->voucher_type, ['Journal Entry', 'Opening Entry', 'Bank Entry', 'Cash Entry', 'Contra Entry', 'Depreciation Entry', 'Exchange Rate Revaluation'], true) ? $j->voucher_type : 'Journal Entry',
                    'title' => mb_substr((string) ($j->title ?: $j->name), 0, 140), 'total_debit' => Masters::amount($j->total_debit), 'total_credit' => Masters::amount($j->total_credit),
                    'user_remark' => $this->text($j->user_remark ?? $j->remark ?? null), 'docstatus' => 1, 'created_at' => $j->creation, 'updated_at' => $j->modified,
                ]);
                $this->links->put('Journal Entry', $j->name, $id);
                $this->rows('journal_entry', $id, 'accounts', ($accounts[$j->name] ?? collect())->map(fn ($a) => [
                    'account_id' => $this->links->get('Account', $a->account), 'cost_center_id' => $this->links->get('Cost Center', $a->cost_center),
                    'debit_in_account_currency' => Masters::amount($a->debit_in_account_currency), 'credit_in_account_currency' => Masters::amount($a->credit_in_account_currency),
                    'exchange_rate' => $a->exchange_rate ?: 1, 'debit' => Masters::amount($a->debit), 'credit' => Masters::amount($a->credit), 'user_remark' => $this->text($a->user_remark ?? null),
                ]));
                $this->report->count(__('Journal entries'));
            }
        });
    }

    private function stockEntries(): void
    {
        $types = ['Material Receipt', 'Material Issue', 'Material Transfer'];
        $this->documents('Stock Entry', function (Collection $rows) use ($types) {
            $details = $this->children('Stock Entry Detail', $rows);
            foreach ($rows as $s) {
                $purpose = $s->purpose ?: $s->stock_entry_type;
                $id = $this->insert('stock_entries', [
                    'name' => $s->name, 'company_id' => $this->companyId, 'stock_entry_type' => in_array($purpose, $types, true) ? $purpose : 'Material Transfer',
                    'posting_date' => $s->posting_date, 'from_warehouse_id' => $this->links->get('Warehouse', $s->from_warehouse), 'to_warehouse_id' => $this->links->get('Warehouse', $s->to_warehouse),
                    'total_value' => Masters::amount(max((float) $s->total_outgoing_value, (float) $s->total_incoming_value)),
                    'remarks' => $this->text($s->remarks), 'docstatus' => 1, 'created_at' => $s->creation, 'updated_at' => $s->modified,
                ]);
                if (! in_array($purpose, $types, true)) {
                    $this->report->skip(__('Stock entry of a kind Zanix doesn\'t have, kept as a transfer (its stock and accounting entries are exact)'), "{$s->name} ({$purpose})");
                }
                $this->links->put('Stock Entry', $s->name, $id);
                $this->rows('stock_entry', $id, 'items', ($details[$s->name] ?? collect())->map(fn ($d) => [
                    'item_id' => $this->links->get('Item', $d->item_code), 's_warehouse_id' => $this->links->get('Warehouse', $d->s_warehouse), 't_warehouse_id' => $this->links->get('Warehouse', $d->t_warehouse),
                    'qty' => $d->qty, 'uom_id' => $this->links->get('UOM', $d->uom), 'conversion_factor' => $d->conversion_factor, 'transfer_qty' => $d->transfer_qty,
                    'basic_rate' => $d->basic_rate, 'amount' => Masters::amount($d->amount), 'expense_account_id' => $this->links->get('Account', $d->expense_account),
                    'cost_center_id' => $this->links->get('Cost Center', $d->cost_center), 'batch_id' => $this->links->get('Batch', $d->batch_no ?? null), 'serial_nos' => $d->serial_no ?? null,
                ]));
                $this->report->count(__('Stock entries'));
            }
        });
    }

    private function stockCounts(): void
    {
        $this->documents('Stock Reconciliation', function (Collection $rows) {
            $items = $this->children('Stock Reconciliation Item', $rows);
            foreach ($rows as $s) {
                $id = $this->insert('stock_reconciliations', [
                    'name' => $s->name, 'company_id' => $this->companyId, 'purpose' => $s->purpose === 'Opening Stock' ? 'Opening Stock' : 'Stock Count', 'posting_date' => $s->posting_date,
                    'difference_account_id' => $this->links->get('Account', $s->expense_account), 'difference_amount' => Masters::amount($s->difference_amount),
                    'remarks' => $this->text($s->remarks ?? null), 'docstatus' => 1, 'created_at' => $s->creation, 'updated_at' => $s->modified,
                ]);
                $this->links->put('Stock Reconciliation', $s->name, $id);
                $this->rows('stock_reconciliation', $id, 'items', ($items[$s->name] ?? collect())->map(fn ($i) => [
                    'item_id' => $this->links->get('Item', $i->item_code), 'warehouse_id' => $this->links->get('Warehouse', $i->warehouse), 'qty' => $i->qty,
                    'valuation_rate' => $i->valuation_rate, 'current_qty' => $i->current_qty, 'current_valuation_rate' => $i->current_valuation_rate, 'amount_difference' => Masters::amount($i->amount_difference),
                ]));
                $this->report->count(__('Stock counts'));
            }
        });
    }

    private function yearClosings(): void
    {
        $this->documents('Period Closing Voucher', function (Collection $rows) {
            foreach ($rows as $v) {
                $id = $this->insert('year_closings', [
                    'name' => $v->name, 'company_id' => $this->companyId, 'fiscal_year_id' => $this->links->get('Fiscal Year', $v->fiscal_year), 'posting_date' => $v->posting_date ?? $v->period_end_date,
                    'closing_account_id' => $this->links->get('Account', $v->closing_account_head), 'split_among_partners' => false, 'net_profit' => '0',
                    'remarks' => $this->text($v->remarks ?? null), 'docstatus' => 1, 'created_at' => $v->creation, 'updated_at' => $v->modified,
                ]);
                $this->links->put('Period Closing Voucher', $v->name, $id);
                $this->report->count(__('Year closings'));
            }
        });
    }

    /** What isn't copied as documents, and why, so nobody wonders where it went. */
    private function leftBehind(): void
    {
        foreach (array_filter(['Sales Invoice', 'Purchase Invoice', 'Payment Entry', 'Journal Entry', 'Stock Entry'], $this->source->has(...)) as $doctype) {
            $drafts = $this->source->table($doctype)->where(['company' => $this->erpCompany, 'docstatus' => 0])->count();
            $drafts && $this->report->skip(__('Drafts (never submitted in ERPNext)'), "{$drafts} × {$doctype}");
        }
        if ($this->source->has('POS Invoice') && ($pos = $this->source->table('POS Invoice')->where(['company' => $this->erpCompany, 'docstatus' => 1])->count())) {
            $this->report->skip(__('POS receipts: ERPNext added them up into the sales invoices that came over, with all their money and stock'), trans_choice(':count receipt|:count receipts', $pos));
        }
    }

    /** Submitted documents of a doctype in this company, oldest first, in chunks; ones brought over before are skipped. */
    private function documents(string $doctype, callable $handle): void
    {
        if (! $this->source->has($doctype)) {
            return;
        }
        $date = $this->source->hasColumn($doctype, 'posting_date') ? 'posting_date' : 'period_end_date'; // year closings have no posting date in ERPNext 15
        $this->source->slices($doctype, ['company' => $this->erpCompany, 'docstatus' => 1], [$date, 'creation', 'name'], self::CHUNK, function (Collection $rows) use ($doctype, $handle) {
            $rows = $rows->reject(fn ($r) => $this->links->has($doctype, $r->name) || $this->links->has($doctype.' Return', $r->name));
            $rows->isNotEmpty() && DB::transaction(fn () => $handle($rows->values()));
        });
    }

    /** @return Collection<string, Collection<int, object>> child rows by parent name */
    private function children(string $doctype, Collection $parents): Collection
    {
        $columns = array_values(array_filter(self::COLUMNS[$doctype], fn ($c) => $this->source->hasColumn($doctype, $c)));

        return $this->source->table($doctype)->whereIn('parent', $parents->pluck('name'))->orderBy('idx')->get(['parent', ...$columns])->groupBy('parent');
    }

    private function rows(string $parentType, int $parentId, string $field, Collection $rows): void
    {
        $now = now();
        $rows = $rows->values()->map(fn (array $row, int $i) => $row + ['parent_type' => $parentType, 'parent_id' => $parentId, 'parent_field' => $field, 'idx' => $i + 1, 'created_at' => $now, 'updated_at' => $now]);
        $rows->isNotEmpty() && DB::table(DB::table('doc_types')->where('name', $this->childDocType($parentType, $field))->value('table_name'))->insert($rows->all());
    }

    private function childDocType(string $parentType, string $field): string
    {
        static $map = [];

        return $map[$parentType][$field] ??= (string) DB::table('doc_fields')->join('doc_types', 'doc_types.id', '=', 'doc_fields.doc_type_id')
            ->where(['doc_types.name' => $parentType, 'doc_fields.fieldname' => $field])->value('doc_fields.options');
    }

    /** The Zanix doctype and id an ERPNext document became, e.g. a return invoice → [sales_return, 12]. */
    public function voucher(string $doctype, ?string $name): array
    {
        return match (true) {
            $doctype === 'Sales Invoice' && $this->links->has('Sales Invoice Return', (string) $name) => ['sales_return', $this->links->get('Sales Invoice Return', $name)],
            $doctype === 'Purchase Invoice' && $this->links->has('Purchase Invoice Return', (string) $name) => ['purchase_return', $this->links->get('Purchase Invoice Return', $name)],
            default => [Ledgers::VOUCHER_TYPES[$doctype] ?? null, $this->links->get($doctype, $name)],
        };
    }

    /** The payment method for an account: ERPNext's own when it has one, else one named after the account (made once). */
    private function method(?int $account, ?string $mode): ?int
    {
        $byMode = $this->links->get('Mode of Payment', $mode);
        if ($byMode && (int) DB::table('payment_methods')->where('id', $byMode)->value('account_id') === $account) {
            return $byMode;
        }

        return $this->methods[$account] ??= (int) (DB::table('payment_methods')->where(['company_id' => $this->companyId, 'account_id' => $account])->value('id')
            ?? $this->insert('payment_methods', ['company_id' => $this->companyId, 'method_name' => DB::table('accounts')->where('id', $account)->value('account_name'), 'account_id' => $account, 'is_enabled' => true]));
    }

    private function status(mixed $outstanding, mixed $grand): string
    {
        return match (true) {
            bccomp((string) $outstanding, '0', 3) <= 0 => 'Paid',
            bccomp((string) $outstanding, (string) $grand, 3) < 0 => 'Partly Paid',
            default => 'Unpaid',
        };
    }

    private function currency(?string $code): ?int
    {
        static $ids = [];

        return $code ? ($ids[$code] ??= (int) DB::table('currencies')->where('code', $code)->value('id')) : null;
    }

    /** Returns are negative in ERPNext; Zanix keeps return amounts positive. */
    private function abs(mixed $value, int $scale = 3): string
    {
        return ltrim($scale === 3 ? Masters::amount($value) : bcadd((string) ($value ?? '0'), '0', $scale), '-');
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
    }
}

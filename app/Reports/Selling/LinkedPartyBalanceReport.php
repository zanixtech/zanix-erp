<?php

namespace App\Reports\Selling;

use App\Filament\App\Pages\Documents\EditDocument;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use Illuminate\Support\Facades\DB;

/**
 * A customer who is also a supplier (spec §6.1): what they owe us, what we
 * owe them, and the one net balance.
 */
class LinkedPartyBalanceReport extends AccountingReport
{
    public static function key(): string
    {
        return 'linked-party-balances';
    }

    public function label(): string
    {
        return __('Linked Party Balances');
    }

    public function description(): string
    {
        return __('Customers who are also suppliers: what they owe, what you owe them, and the net.');
    }

    public function docType(): string
    {
        return 'customer';
    }

    public function filters(User $user): array
    {
        return [$this->companyField($user)];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id']];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $balance = fn (string $type, array $ids) => DB::table('gl_entries')->where(['company_id' => $company->id, 'party_type' => $type, 'is_cancelled' => false])
            ->whereIn('party_id', $ids)->groupBy('party_id')->selectRaw('party_id, sum(debit) - sum(credit) as balance')->pluck('balance', 'party_id');

        $pairs = DB::table('customers')->join('suppliers', 'suppliers.id', '=', 'customers.linked_supplier_id')
            ->orderBy('customers.customer_name')->get(['customers.id', 'customers.customer_name', 'suppliers.id as supplier_id', 'suppliers.supplier_name']);
        $receivable = $balance('customer', $pairs->pluck('id')->all());
        $payable = $balance('supplier', $pairs->pluck('supplier_id')->all());

        $rows = $pairs->map(function ($p) use ($receivable, $payable) {
            $theyOwe = bcadd((string) ($receivable[$p->id] ?? '0'), '0', 3);
            $weOwe = bcmul(bcadd((string) ($payable[$p->supplier_id] ?? '0'), '0', 3), '-1', 3);
            $net = bcsub($theyOwe, $weOwe, 3);

            return ['customer' => $p->customer_name, '_url' => EditDocument::getUrl(['doctype' => 'customer', 'id' => $p->id]), 'supplier' => $p->supplier_name,
                'they_owe' => $theyOwe, 'we_owe' => $weOwe, 'net' => $net,
                'direction' => match (bccomp($net, '0', 3)) {
                    1 => __('They owe you'), -1 => __('You owe them'), default => __('Settled')
                }];
        })->all();
        $sum = fn (string $key) => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$key], 3), '0');

        return new ReportResult(
            columns: [
                ['key' => 'customer', 'label' => __('Customer')],
                ['key' => 'supplier', 'label' => __('Supplier')],
                ['key' => 'they_owe', 'label' => __('They Owe (as Customer)'), 'type' => 'currency'],
                ['key' => 'we_owe', 'label' => __('You Owe (as Supplier)'), 'type' => 'currency'],
                ['key' => 'net', 'label' => __('Net'), 'type' => 'currency'],
                ['key' => 'direction', 'label' => ''],
            ],
            rows: $rows,
            totals: ['customer' => __('Total'), 'they_owe' => $sum('they_owe'), 'we_owe' => $sum('we_owe'), 'net' => $sum('net')],
            decimals: self::decimals($company),
            notes: [__('Net = what they owe you as a customer − what you owe them as a supplier, in the company\'s currency. Advances count.')],
            subtitle: $company->name.' · '.__('As of :date', ['date' => now()->toDateString()]),
        );
    }
}

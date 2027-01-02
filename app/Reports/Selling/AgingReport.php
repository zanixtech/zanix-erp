<?php

namespace App\Reports\Selling;

use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Models\User;
use App\Reports\Accounting\AccountingReport;
use App\Reports\ReportResult;
use App\Selling\Controllers\CustomerAdjustmentController;
use App\Selling\Territories;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who owes what and for how long (spec §6.1: an aging report showing who is
 * overdue and by how long), per invoice or per party, in the company's
 * currency; advances not yet allocated reduce the balance.
 */
abstract class AgingReport extends AccountingReport
{
    abstract protected function receivable(): bool;

    public function docType(): string
    {
        return $this->receivable() ? 'sales_invoice' : 'purchase_invoice';
    }

    public function filters(User $user): array
    {
        $parties = $this->receivable() ? 'customers' : 'suppliers';

        return [
            $this->companyField($user),
            Input::link('party_id', $this->receivable() ? __('Customer') : __('Supplier'), substr($parties, 0, -1)),
            ...($this->receivable() ? [Input::link('territory_id', __('Territory'), 'territory')->help(__('Customers in it, and in the zones inside it.'))] : []),
            Input::toggle('summary', $this->receivable() ? __('One line per customer') : __('One line per supplier')),
        ];
    }

    public function defaults(User $user): array
    {
        return ['company_id' => $this->baseDefaults($user)['company_id'], 'party_id' => null, 'territory_id' => null, 'summary' => false];
    }

    public function run(array $filters, User $user): ReportResult
    {
        $company = $this->company($filters, $user);
        $today = now()->toDateString();
        [$table, $party, $parties, $name] = $this->receivable()
            ? ['sales_invoices', 'customer_id', 'customers', 'customer_name']
            : ['purchase_invoices', 'supplier_id', 'suppliers', 'supplier_name'];
        // A territory keeps the customers in it and in its zones.
        $territories = $this->receivable() && filled($filters['territory_id'] ?? null) ? Territories::withZones((int) $filters['territory_id']) : null;
        $inTerritory = fn ($q) => $q->when($territories !== null, fn ($q) => $q->whereIn('p.territory_id', $territories));
        $buckets = ['not_due' => '0', 'b30' => '0', 'b60' => '0', 'b90' => '0', 'b90p' => '0'];

        $rows = [];
        $invoices = DB::table("{$table} as i")->join("{$parties} as p", 'p.id', '=', "i.{$party}")
            ->where(['i.company_id' => $company->id, 'i.docstatus' => 1])->where('i.outstanding_amount', '>', 0)
            ->when(filled($filters['party_id'] ?? null), fn ($q) => $q->where("i.{$party}", $filters['party_id']))->tap($inTerritory)
            ->orderBy("p.{$name}")->orderBy('i.due_date')
            ->get(['i.id', 'i.name', 'i.posting_date', 'i.due_date', 'i.outstanding_amount', 'i.conversion_rate', "p.{$name} as party", 'p.name as code']);

        $bucketOf = fn (int $days) => match (true) {
            $days <= 0 => 'not_due', $days <= 30 => 'b30', $days <= 60 => 'b60', $days <= 90 => 'b90', default => 'b90p',
        };
        $daysLate = fn ($date) => (int) Carbon::parse($date)->startOfDay()->diffInDays(Carbon::parse($today), false);
        // An invoice in instalments or terms is aged part by part: each part still owed by its own due date (as Late Payers does).
        $parts = DB::table('payment_schedules')->where('parent_type', substr($table, 0, -1))->whereIn('parent_id', $invoices->pluck('id'))->where('outstanding', '>', 0)
            ->orderBy('due_date')->get(['parent_id', 'due_date', 'outstanding'])->groupBy('parent_id');

        foreach ($invoices as $invoice) {
            $amount = bcadd(bcmul((string) $invoice->outstanding_amount, (string) $invoice->conversion_rate, 9), '0.0005', 3);
            $own = $parts->get($invoice->id, collect());
            $split = $buckets;
            if ($own->isNotEmpty() && bccomp((string) $own->sum('outstanding'), (string) $invoice->outstanding_amount, 3) === 0) {
                $left = $amount;
                foreach ($own->values() as $k => $part) {
                    // In the company's currency; the last part takes the rounding.
                    $value = $k === $own->count() - 1 ? $left : bcadd(bcmul((string) $part->outstanding, (string) $invoice->conversion_rate, 9), '0.0005', 3);
                    $left = bcsub($left, $value, 3);
                    $bucket = $bucketOf($daysLate($part->due_date));
                    $split[$bucket] = bcadd($split[$bucket], $value, 3);
                }
                $oldest = $own->first()->due_date;
            } else {
                $oldest = $invoice->due_date ?? $invoice->posting_date;
                $split[$bucketOf($daysLate($oldest))] = $amount;
            }
            $days = $daysLate($oldest);
            $rows[] = ['party' => $invoice->code.' · '.$invoice->party, 'voucher' => $invoice->name, '_url' => DocumentUrls::edit(substr($table, 0, -1), $invoice->id),
                'posting_date' => (string) $invoice->posting_date, 'due_date' => (string) $oldest, 'days' => $days > 0 ? (string) $days : '',
                'outstanding' => $amount] + $split;
        }

        // Balances raised without an invoice are owed from their date; lowered ones not used on an invoice are credit.
        $adjustments = ! $this->receivable() ? [] : DB::table('customer_adjustments as a')->join('customers as p', 'p.id', '=', 'a.customer_id')
            ->where(['a.company_id' => $company->id, 'a.docstatus' => 1])->whereRaw('(a.outstanding_amount > 0 or (a.direction = ? and a.amount > a.credit_used))', [CustomerAdjustmentController::LESS])
            ->when(filled($filters['party_id'] ?? null), fn ($q) => $q->where('a.customer_id', $filters['party_id']))->tap($inTerritory)
            ->orderBy('p.customer_name')->orderBy('a.posting_date')
            ->get(['a.id', 'a.name', 'a.posting_date', 'a.direction', 'a.amount', 'a.credit_used', 'a.outstanding_amount', 'p.customer_name as party', 'p.name as code']);
        foreach ($adjustments as $adjustment) {
            $credit = $adjustment->direction === CustomerAdjustmentController::LESS;
            $amount = $credit ? bcsub((string) $adjustment->credit_used, (string) $adjustment->amount, 3) : (string) $adjustment->outstanding_amount;
            $days = $credit ? 0 : $daysLate($adjustment->posting_date);
            $rows[] = ['party' => $adjustment->code.' · '.$adjustment->party, 'voucher' => $adjustment->name, '_url' => DocumentUrls::edit('customer_adjustment', $adjustment->id),
                'posting_date' => (string) $adjustment->posting_date, 'due_date' => $credit ? __('Credit') : (string) $adjustment->posting_date, 'days' => $days > 0 ? (string) $days : '',
                'outstanding' => $amount] + array_merge($buckets, [$bucketOf($days) => $amount]);
        }

        // Advances: payments not allocated to any invoice reduce what the party owes.
        $advances = DB::table('payment_entries as e')->join("{$parties} as p", 'p.id', '=', "e.{$party}")
            ->where(['e.company_id' => $company->id, 'e.docstatus' => 1])->whereRaw('e.unallocated_amount - e.advance_used > 0')
            ->when(filled($filters['party_id'] ?? null), fn ($q) => $q->where("e.{$party}", $filters['party_id']))->tap($inTerritory)
            ->get(['e.id', 'e.name', 'e.posting_date', DB::raw('e.unallocated_amount - e.advance_used as unallocated_amount'), "p.{$name} as party", 'p.name as code']);
        foreach ($advances as $advance) {
            $amount = bcmul((string) $advance->unallocated_amount, '-1', 3);
            $rows[] = ['party' => $advance->code.' · '.$advance->party, 'voucher' => $advance->name, '_url' => DocumentUrls::edit('payment_entry', $advance->id),
                'posting_date' => (string) $advance->posting_date, 'due_date' => __('Advance'), 'days' => '', 'outstanding' => $amount] + array_merge($buckets, ['not_due' => $amount]);
        }

        // Return credit not used on its invoice, nor paid back, stays on the account too.
        $used = $this->receivable() ? 'r.applied_to_invoice + r.refunded_amount + r.credit_used' : 'r.applied_to_invoice + r.credit_used';
        $returns = DB::table(($this->receivable() ? 'sales_returns' : 'purchase_returns').' as r')->join("{$parties} as p", 'p.id', '=', "r.{$party}")
            ->where(['r.company_id' => $company->id, 'r.docstatus' => 1])->when(! $this->receivable(), fn ($q) => $q->where('r.refund_mode', 'Credit on account'))->whereRaw("{$used} < r.grand_total")
            ->when(filled($filters['party_id'] ?? null), fn ($q) => $q->where("r.{$party}", $filters['party_id']))->tap($inTerritory)
            ->get(['r.id', 'r.name', 'r.posting_date', 'r.grand_total', DB::raw("{$used} as applied_to_invoice"), 'r.conversion_rate', "p.{$name} as party", 'p.name as code']);
        foreach ($returns as $return) {
            $amount = bcmul(bcadd(bcmul(bcsub((string) $return->grand_total, (string) $return->applied_to_invoice, 3), (string) $return->conversion_rate, 9), '0.0005', 3), '-1', 3);
            $rows[] = ['party' => $return->code.' · '.$return->party, 'voucher' => $return->name, '_url' => DocumentUrls::edit($this->receivable() ? 'sales_return' : 'purchase_return', $return->id),
                'posting_date' => (string) $return->posting_date, 'due_date' => __('Credit'), 'days' => '', 'outstanding' => $amount] + array_merge($buckets, ['not_due' => $amount]);
        }

        if (! empty($filters['summary'])) {
            $rows = collect($rows)->groupBy('party')->map(fn ($group, $partyName) => ['party' => $partyName]
                + collect(['outstanding', ...array_keys($buckets)])->mapWithKeys(fn ($k) => [$k => $group->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$k], 3), '0')])->all())
                ->values()->all();
        }
        $totals = ['party' => __('Total')] + collect(['outstanding', ...array_keys($buckets)])->mapWithKeys(fn ($k) => [$k => collect($rows)->reduce(fn (string $s, $r) => bcadd($s, (string) $r[$k], 3), '0')])->all();

        return new ReportResult(
            columns: array_values(array_filter([
                ['key' => 'party', 'label' => $this->receivable() ? __('Customer') : __('Supplier')],
                empty($filters['summary']) ? ['key' => 'voucher', 'label' => __('Document')] : null,
                empty($filters['summary']) ? ['key' => 'due_date', 'label' => __('Due Date')] : null,
                empty($filters['summary']) ? ['key' => 'days', 'label' => __('Days Overdue')] : null,
                ['key' => 'outstanding', 'label' => __('Outstanding'), 'type' => 'currency'],
                ['key' => 'not_due', 'label' => __('Not Due'), 'type' => 'currency'],
                ['key' => 'b30', 'label' => __('1–30 Days'), 'type' => 'currency'],
                ['key' => 'b60', 'label' => __('31–60 Days'), 'type' => 'currency'],
                ['key' => 'b90', 'label' => __('61–90 Days'), 'type' => 'currency'],
                ['key' => 'b90p', 'label' => __('Over 90 Days'), 'type' => 'currency'],
            ])),
            rows: $rows,
            totals: $totals,
            decimals: self::decimals($company),
            currency: $company->defaultCurrency?->code,
            subtitle: $company->name.' · '.__('As of :date', ['date' => $today]),
        );
    }
}

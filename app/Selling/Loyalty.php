<?php

namespace App\Selling;

use App\Accounting\GeneralLedger;
use App\Models\Company;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loyalty points (spec §6.3): an invoice earns points on what the customer
 * really pays, and can spend points, whose value comes off what is owed (an
 * expense, like a discount paid by the company). Points are used oldest
 * first; earned points expire after the program's days.
 */
class Loyalty
{
    public function __construct(private readonly GeneralLedger $ledger) {}

    public function program(?int $customerId): ?object
    {
        $id = $customerId ? DB::table('customers')->where('id', $customerId)->value('loyalty_program_id') : null;

        return $id ? DB::table('loyalty_programs')->where(['id' => $id, 'is_enabled' => true])->first() : null;
    }

    public function balance(int $customerId, string $date): int
    {
        return (int) $this->unexpired($customerId, $date)->sum(DB::raw('points - used'));
    }

    /** On submit (before any paid-now payment): spend the points, then earn new ones. */
    public function onInvoiceSubmit(Document $invoice): void
    {
        $program = $this->program((int) $invoice->customer_id);
        if (! $program) {
            return;
        }
        $date = $invoice->posting_date->toDateString();
        $company = Company::query()->findOrFail($invoice->company_id);
        $spent = (int) $invoice->redeem_points;
        if ($spent > 0) {
            $consumed = $this->consume((int) $invoice->customer_id, $date, $spent, __(':customer has only :points points to spend now.', ['customer' => DB::table('customers')->where('id', $invoice->customer_id)->value('customer_name'), 'points' => $this->balance((int) $invoice->customer_id, $date)]));
            $this->entry($invoice, $program, -$spent, null, $consumed);
            $amount = (string) $invoice->loyalty_amount;
            $this->ledger->post($invoice, $company->id, $date, [
                ['account_id' => (int) $program->expense_account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $invoice->cost_center_id ?: $company->default_cost_center_id, 'remarks' => __('Loyalty points spent')],
                ['account_id' => (int) ($invoice->receivable_account_id ?: $company->default_receivable_account_id), 'debit' => '0', 'credit' => $amount, 'party_type' => 'customer', 'party_id' => (int) $invoice->customer_id,
                    'cost_center_id' => $invoice->cost_center_id ?: $company->default_cost_center_id, 'remarks' => __('Loyalty points spent')],
            ], auth()->user());
            Credits::settle('sales_invoice', (int) $invoice->getKey(), $amount);
        }

        $paid = bcsub(bcmul((string) $invoice->net_total, (string) ($invoice->conversion_rate ?: '1'), 3), (string) $invoice->loyalty_amount, 3);
        $earned = bccomp($paid, '0', 3) > 0 ? (int) bcdiv($paid, (string) $program->amount_per_point, 0) : 0;
        if ($earned > 0) {
            $this->entry($invoice, $program, $earned, $program->expiry_days ? $invoice->posting_date->copy()->addDays((int) $program->expiry_days)->toDateString() : null);
        }
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update(['loyalty_points' => $earned]);
    }

    /** A cancelled invoice or return gives back the points it spent and takes back those it earned. */
    public function onCancel(string $voucherType, int $voucherId): void
    {
        foreach (DB::table('loyalty_point_entries')->where(['voucher_type' => $voucherType, 'voucher_id' => $voucherId, 'is_cancelled' => false])->get() as $entry) {
            foreach (json_decode((string) $entry->consumed, true) ?: [] as $id => $points) {
                DB::table('loyalty_point_entries')->where('id', $id)->decrement('used', $points);
            }
            DB::table('loyalty_point_entries')->where('id', $entry->id)->update(['is_cancelled' => true]);
        }
    }

    /** A return takes back its share of the points its invoice earned. */
    public function onReturnSubmit(Document $return): void
    {
        $invoice = DB::table('sales_invoices')->find($return->return_against_id);
        if (! $invoice) {
            return; // without a receipt there is no earning to take back
        }
        $earned = DB::table('loyalty_point_entries')->where(['voucher_type' => 'sales_invoice', 'voucher_id' => $invoice->id, 'is_cancelled' => false])->where('points', '>', 0)->first();
        if (! $earned || bccomp((string) $invoice->net_total, '0', 3) <= 0) {
            return;
        }
        $back = min((int) bcdiv(bcmul((string) $earned->points, (string) $return->net_total, 9), (string) $invoice->net_total, 0), $earned->points - $earned->used);
        if ($back > 0) {
            DB::table('loyalty_point_entries')->where('id', $earned->id)->increment('used', $back);
            $this->entry($return, DB::table('loyalty_programs')->find($earned->loyalty_program_id), -$back, null, [$earned->id => $back], (int) $invoice->customer_id);
        }
    }

    /** @return array<int, int> earning row => points taken from it, oldest expiry first */
    private function consume(int $customerId, string $date, int $points, string $error): array
    {
        $taken = [];
        foreach ($this->unexpired($customerId, $date)->whereRaw('points > used')->orderByRaw('expiry_date is null, expiry_date')->orderBy('id')->lockForUpdate()->get() as $row) {
            $take = min($points, $row->points - $row->used);
            DB::table('loyalty_point_entries')->where('id', $row->id)->increment('used', $take);
            $taken[$row->id] = $take;
            $points -= $take;
            if ($points === 0) {
                return $taken;
            }
        }
        throw ValidationException::withMessages(['redeem_points' => $error]);
    }

    private function unexpired(int $customerId, string $date)
    {
        return DB::table('loyalty_point_entries')->where(['customer_id' => $customerId, 'is_cancelled' => false])->where('points', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $date));
    }

    private function entry(Document $voucher, object $program, int $points, ?string $expiry, ?array $consumed = null, ?int $customerId = null): void
    {
        DB::table('loyalty_point_entries')->insert([
            'company_id' => $voucher->company_id, 'customer_id' => $customerId ?? $voucher->customer_id, 'loyalty_program_id' => $program->id,
            'voucher_type' => $voucher->docType()->name, 'voucher_id' => $voucher->getKey(), 'voucher_no' => $voucher->name, 'posting_date' => $voucher->posting_date->toDateString(),
            'points' => $points, 'expiry_date' => $expiry, 'consumed' => $consumed ? json_encode($consumed) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Selling\Approvals;
use App\Selling\Credits;
use App\Selling\PartyAccounts;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A discount given on a submitted sales invoice ("Give Discount", as on NLD):
 * the discount account is debited and the customer's receivable credited, at
 * the invoice's own exchange rate, so the receivable comes off exactly as it
 * was booked. What the invoice still owes drops; the invoice itself stays.
 * Cancelling reverses the ledger and owes it again.
 */
class InvoiceDiscountController extends DocumentController
{
    public function __construct(private readonly GeneralLedger $ledger) {}

    public function prepare(array $data): array
    {
        $invoice = filled($data['sales_invoice_id'] ?? null) ? DB::table('sales_invoices')->find($data['sales_invoice_id']) : null;
        if (! $invoice) {
            return $data;
        }
        $data['customer_id'] = $invoice->customer_id;
        $data['company_id'] = $invoice->company_id;
        $data['currency_id'] = $invoice->currency_id;
        $data['conversion_rate'] = (string) $invoice->conversion_rate;
        if (blank($data['discount_account_id'] ?? null)) {
            // The territory's discount account (the one its invoices book discounts in), else the invoice's own.
            $data['discount_account_id'] = PartyAccounts::territory((int) $invoice->company_id, $invoice->territory_id ? (int) $invoice->territory_id : null)?->discount_account_id
                ?? $invoice->discount_account_id;
        }
        if (blank($data['cost_center_id'] ?? null)) {
            $data['cost_center_id'] = $invoice->cost_center_id ?: Company::query()->find($invoice->company_id)?->default_cost_center_id;
        }
        $data['base_amount'] = Decimal::is($data['amount'] ?? null) ? bcadd(bcmul((string) $data['amount'], (string) $invoice->conversion_rate, 9), '0.0005', 3) : '0';

        return $data;
    }

    public function validate(array $data, ?Document $existing): void
    {
        $invoice = filled($data['sales_invoice_id'] ?? null) ? DB::table('sales_invoices')->find($data['sales_invoice_id']) : null;
        if (! $invoice || (int) $invoice->docstatus !== 1) {
            throw ValidationException::withMessages(['sales_invoice_id' => __('Choose a submitted sales invoice. A draft can take a discount on itself; a cancelled one owes nothing.')]);
        }
        $errors = [];
        if (bccomp((string) $invoice->total_taxes, '0', 3) !== 0) {
            // Its tax was worked out on the full amount; a discount after the sale would leave the tax too high.
            $errors['sales_invoice_id'] = __(':name has taxes, which a discount after the sale would leave too high. Make a return for the amount instead.', ['name' => $invoice->name]);
        }
        $amount = (string) ($data['amount'] ?? '');
        if (! Decimal::is($amount) || bccomp($amount, '0', 3) <= 0 || bccomp($amount, (string) $invoice->outstanding_amount, 3) > 0) {
            $errors['amount'] = __('The discount must be more than 0 and no more than the :left still owed on :name.', ['left' => (string) $invoice->outstanding_amount, 'name' => $invoice->name]);
        }
        if (filled($data['posting_date'] ?? null) && $data['posting_date'] < $invoice->posting_date) {
            $errors['posting_date'] = __('The discount can\'t be dated before the invoice (:date).', ['date' => $invoice->posting_date]);
        }
        $account = filled($data['discount_account_id'] ?? null) ? Account::query()->find($data['discount_account_id']) : null;
        if (! $account || (int) $account->company_id !== (int) $invoice->company_id || $account->is_group || ! in_array($account->root_type, ['Income', 'Expense'], true)) {
            $errors['discount_account_id'] = __('Choose a discount account of the invoice\'s company: an income or expense account, not a group.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function beforeSubmit(Document $document): void
    {
        // Someone may have been paid or given a discount meanwhile: check again under a lock.
        $invoice = DB::table('sales_invoices')->where('id', $document->sales_invoice_id)->lockForUpdate()->first();
        if ((int) $invoice->docstatus !== 1) {
            throw ValidationException::withMessages(['sales_invoice_id' => __(':name is no longer submitted.', ['name' => $invoice->name])]);
        }
        if (bccomp((string) $document->amount, (string) $invoice->outstanding_amount, 3) > 0) {
            throw ValidationException::withMessages(['amount' => __(':name has only :left still owed now; it may have been paid meanwhile. Lower the discount.', ['name' => $invoice->name, 'left' => (string) $invoice->outstanding_amount])]);
        }
        $this->checkLimit($document, $invoice, auth()->user());
    }

    public function onSubmit(Document $document): void
    {
        $invoice = DB::table('sales_invoices')->find($document->sales_invoice_id);
        $company = Company::query()->findOrFail($invoice->company_id);
        $base = (string) $document->base_amount;
        $costCenter = $document->cost_center_id ?: $company->default_cost_center_id;
        $this->ledger->post($document, $company->id, $document->posting_date->toDateString(), [
            ['account_id' => (int) $document->discount_account_id, 'debit' => $base, 'credit' => '0', 'cost_center_id' => $costCenter, 'remarks' => __('Discount on :name', ['name' => $invoice->name])],
            // Off the receivable account the invoice was booked to, for its customer.
            ['account_id' => (int) ($invoice->receivable_account_id ?: $company->default_receivable_account_id), 'debit' => '0', 'credit' => $base,
                'party_type' => 'customer', 'party_id' => (int) $invoice->customer_id, 'cost_center_id' => $costCenter],
        ], auth()->user());
        Credits::settle('sales_invoice', (int) $invoice->id, (string) $document->amount);
    }

    public function onCancel(Document $document): void
    {
        $this->ledger->reverse($document, auth()->user());
        Credits::settle('sales_invoice', (int) $document->sales_invoice_id, bcmul((string) $document->amount, '-1', 3));
    }

    /** The user's maximum discount (spec §6.3) counts the invoice's own discount and every discount given after it. */
    private function checkLimit(Document $document, object $invoice, ?User $user): void
    {
        $limit = $user ? app(Approvals::class)->maxDiscount($user) : null;
        $total = (string) $invoice->total;
        if ($limit === null || bccomp($total, '0', 3) <= 0) {
            return;
        }
        $given = (string) DB::table('invoice_discounts')->where(['sales_invoice_id' => $invoice->id, 'docstatus' => 1])->where('id', '!=', $document->getKey())->sum('amount');
        $all = bcadd(bcadd((string) $invoice->discount_amount, $given, 3), (string) $document->amount, 3);
        $pct = bcdiv(bcmul($all, '100', 9), $total, 9);
        if (bccomp($pct, $limit, 3) > 0) {
            throw ValidationException::withMessages(['amount' => __('With this, :name would have :pct% off in all, more than your :limit% limit. Ask someone allowed a bigger discount.', [
                'name' => $invoice->name, 'pct' => rtrim(rtrim(bcadd($pct, '0.005', 2), '0'), '.'), 'limit' => rtrim(rtrim((string) $limit, '0'), '.'),
            ])]);
        }
    }
}

<?php

namespace App\Selling;

use App\Models\Company;
use App\Models\Document;
use App\Selling\Controllers\PaymentEntryController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Advances and return credit used on later invoices (spec §6.1). A payment's
 * unallocated part and a return's credit left on the account both already sit
 * on the party's account, so using them on an invoice posts nothing: it only
 * lowers what the invoice still owes and what is left of the advance or credit.
 * Kept to the company's currency, where no exchange difference can arise, and,
 * for suppliers, to one payable account (Hunar, 2026-12-23): a shop's credit
 * isn't used on another shop's invoices, as nothing would move it between them.
 */
class Credits
{
    /** What the party has left to use, oldest first: [source_type, source_id, name, date, left]. */
    public function available(string $invoiceType, object $invoice): Collection
    {
        $sales = $invoiceType === 'sales_invoice';
        $party = $sales ? 'customer_id' : 'supplier_id';
        $company = Company::query()->findOrFail($invoice->company_id);
        $currency = $company->default_currency_id;
        $sameAccount = fn ($q) => $sales ? $q : self::owedIn($q, $invoice->payable_account_id ?? null, $company);

        $payments = DB::table('payment_entries')
            ->where(['company_id' => $invoice->company_id, $party => $invoice->{$party}, 'docstatus' => 1, 'payment_type' => $sales ? 'Receive' : 'Pay'])
            ->whereRaw('unallocated_amount - advance_used > 0')->tap($sameAccount)
            ->get(['id', 'name', 'posting_date', DB::raw('unallocated_amount - advance_used as left_amount')])
            ->map(fn ($p) => ['payment_entry', (int) $p->id, $p->name, (string) $p->posting_date, (string) $p->left_amount]);

        $kind = $sales ? 'sales_return' : 'purchase_return';
        $returns = DB::table($kind.'s')
            ->where(['company_id' => $invoice->company_id, $party => $invoice->{$party}, 'docstatus' => 1, 'refund_mode' => 'Credit on account', 'currency_id' => $currency])
            // A purchase return's share of the tax withheld isn't the supplier's to give back.
            ->whereRaw(($left = $sales ? 'grand_total - applied_to_invoice - credit_used' : 'grand_total - withheld_share - applied_to_invoice - credit_used').' > 0')->tap($sameAccount)
            ->get(['id', 'name', 'posting_date', DB::raw($left.' as left_amount')])
            ->map(fn ($r) => [$kind, (int) $r->id, $r->name, (string) $r->posting_date, (string) $r->left_amount]);

        return $payments->concat($returns)->sortBy(fn ($s) => $s[3].sprintf('%012d', $s[1]))->values();
    }

    /** Takes the party's advances and credit, oldest first, off what the invoice still owes. */
    public function apply(Document $invoice): Document
    {
        $type = $invoice->docType()->name;
        $row = DB::table($type.'s')->where('id', $invoice->getKey())->lockForUpdate()->first();
        $company = Company::query()->findOrFail($row->company_id);
        if ((int) $row->currency_id !== (int) $company->default_currency_id) {
            throw ValidationException::withMessages(['docstatus' => __('This invoice is in another currency than the company\'s. Settle it with a Payment, which handles the exchange difference.')]);
        }
        $sources = $this->available($type, $row);
        if (bccomp((string) $row->outstanding_amount, '0', 3) <= 0 || $sources->isEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('There is nothing to use: the invoice is paid, or the :party has no advance or credit left.', ['party' => $type === 'sales_invoice' ? __('customer') : __('supplier')])]);
        }

        $left = (string) $row->outstanding_amount;
        $idx = (int) DB::table('credit_allocations')->where(['parent_type' => $type, 'parent_id' => $row->id])->max('idx');
        foreach ($sources as [$sourceType, $sourceId, $name, , $available]) {
            if (bccomp($left, '0', 3) <= 0) {
                break;
            }
            // Lock the source and read what is really left, in case it was used meanwhile.
            $available = $this->left($sourceType, $sourceId);
            $amount = bccomp($available, $left, 3) < 0 ? $available : $left;
            if (bccomp($amount, '0', 3) <= 0) {
                continue;
            }
            DB::table('credit_allocations')->insert([
                'parent_type' => $type, 'parent_id' => $row->id, 'parent_field' => 'advances', 'idx' => ++$idx,
                'source_type' => $sourceType, 'source_id' => $sourceId, 'source_name' => $name,
                'posting_date' => now()->toDateString(), 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table($this->table($sourceType))->where('id', $sourceId)->increment($this->usedColumn($sourceType), $amount);
            $left = bcsub($left, $amount, 3);
        }
        self::settle($type, (int) $row->id, bcsub((string) $row->outstanding_amount, $left, 3));

        return $invoice->refresh();
    }

    /**
     * Uses what is left of a payment (its unallocated money, the party's credit) on the party's
     * unpaid invoices, oldest due first, then oldest invoice: the last one reached may be partly
     * paid. Like apply(), it posts nothing (the money is already on the party's account) and
     * keeps to invoices in the company's currency. Returns how many invoices it paid.
     */
    public function applySource(string $sourceType, int $sourceId): int
    {
        return DB::transaction(function () use ($sourceType, $sourceId) {
            $source = DB::table($this->table($sourceType))->where('id', $sourceId)->first();
            if (! $source || (int) $source->docstatus !== 1) {
                throw ValidationException::withMessages(['docstatus' => __('Only a submitted payment\'s credit can be used on invoices.')]);
            }
            $sales = $sourceType === 'payment_entry' ? $source->payment_type === 'Receive' : $sourceType === 'sales_return';
            $type = $sales ? 'sales_invoice' : 'purchase_invoice';
            $party = $sales ? 'customer_id' : 'supplier_id';
            $currency = Company::query()->whereKey($source->company_id)->value('default_currency_id');

            // Invoices first, then the payment: the same order as apply(), so the two never deadlock.
            $ids = DB::table($type.'s')
                ->where(['company_id' => $source->company_id, $party => $source->{$party}, 'docstatus' => 1, 'currency_id' => $currency])
                ->tap(fn ($q) => $sales ? $q : self::owedIn($q, $source->payable_account_id ?? null, Company::query()->findOrFail($source->company_id)))
                ->where('outstanding_amount', '>', 0)->orderBy('id')->lockForUpdate()->pluck('id');
            if ($ids->isEmpty()) {
                throw ValidationException::withMessages(['docstatus' => __('There is nothing to use the credit on: the :party has no unpaid invoices in the company\'s currency.', ['party' => $sales ? __('customer') : __('supplier')])]);
            }
            $left = $this->left($sourceType, $sourceId);
            if (bccomp($left, '0', 3) <= 0) {
                throw ValidationException::withMessages(['docstatus' => __('This payment has no credit left to use.')]);
            }

            $paid = 0;
            $invoices = DB::table($type.'s')->whereIn('id', $ids)
                ->orderByRaw('coalesce(due_date, posting_date)')->orderBy('posting_date')->orderBy('id')->get(['id', 'outstanding_amount']);
            foreach ($invoices as $invoice) {
                if (bccomp($left, '0', 3) <= 0) {
                    break;
                }
                $amount = bccomp($left, (string) $invoice->outstanding_amount, 3) < 0 ? $left : (string) $invoice->outstanding_amount;
                DB::table('credit_allocations')->insert([
                    'parent_type' => $type, 'parent_id' => $invoice->id, 'parent_field' => 'advances',
                    'idx' => (int) DB::table('credit_allocations')->where(['parent_type' => $type, 'parent_id' => $invoice->id])->max('idx') + 1,
                    'source_type' => $sourceType, 'source_id' => $sourceId, 'source_name' => $source->name,
                    'posting_date' => now()->toDateString(), 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table($this->table($sourceType))->where('id', $sourceId)->increment($this->usedColumn($sourceType), $amount);
                self::settle($type, (int) $invoice->id, $amount);
                $left = bcsub($left, $amount, 3);
                $paid++;
            }

            return $paid;
        });
    }

    /** Keeps the supplier documents owed in this payable account (those from before territories had one: in the company's). */
    private static function owedIn($query, mixed $account, Company $company)
    {
        $default = (int) ($company->default_payable_account_id ?: 0);

        return $query->whereRaw('coalesce(payable_account_id, ?) = ?', [$default, (int) ($account ?: $default)]);
    }

    /** A cancelled invoice gives back the advances and credit it used. */
    public function releaseInvoice(string $invoiceType, int $invoiceId): void
    {
        foreach (DB::table('credit_allocations')->where(['parent_type' => $invoiceType, 'parent_id' => $invoiceId])->get() as $allocation) {
            DB::table($this->table($allocation->source_type))->where('id', $allocation->source_id)->decrement($this->usedColumn($allocation->source_type), $allocation->amount);
            DB::table('credit_allocations')->where('id', $allocation->id)->delete();
        }
    }

    /** A cancelled payment or return takes its advance or credit back: the invoices it was used on owe it again. */
    public function releaseSource(string $sourceType, int $sourceId): void
    {
        foreach (DB::table('credit_allocations')->where(['source_type' => $sourceType, 'source_id' => $sourceId])->get() as $allocation) {
            self::settle($allocation->parent_type, (int) $allocation->parent_id, bcmul((string) $allocation->amount, '-1', 3));
            DB::table('credit_allocations')->where('id', $allocation->id)->delete();
        }
        DB::table($this->table($sourceType))->where('id', $sourceId)->update([$this->usedColumn($sourceType) => 0]);
    }

    /** Lowers (a negative amount raises) what an invoice still owes, with its status and schedule. */
    public static function settle(string $invoiceType, int $invoiceId, string $amount): void
    {
        $invoice = DB::table($invoiceType.'s')->where('id', $invoiceId)->lockForUpdate()->first();
        $outstanding = bcsub((string) $invoice->outstanding_amount, $amount, 3);
        $full = bcsub((string) $invoice->grand_total, (string) $invoice->withholding_amount, 3);
        DB::table($invoiceType.'s')->where('id', $invoiceId)->update(['outstanding_amount' => $outstanding, 'status' => match (true) {
            (int) $invoice->docstatus === 2 => 'Cancelled',
            bccomp($outstanding, '0', 3) <= 0 => 'Paid',
            bccomp($outstanding, $full, 3) < 0 => 'Partly Paid',
            default => 'Unpaid',
        }]);
        PaymentEntryController::refreshSchedule($invoiceType, $invoiceId, $outstanding);
    }

    private function left(string $sourceType, int $sourceId): string
    {
        $source = DB::table($this->table($sourceType))->where('id', $sourceId)->lockForUpdate()->first();

        return $sourceType === 'payment_entry'
            ? bcsub((string) $source->unallocated_amount, (string) $source->advance_used, 3)
            : bcsub(bcsub(bcsub((string) $source->grand_total, (string) ($source->withheld_share ?? '0'), 3), (string) $source->applied_to_invoice, 3), (string) $source->credit_used, 3);
    }

    private function table(string $sourceType): string
    {
        return $sourceType === 'payment_entry' ? 'payment_entries' : $sourceType.'s';
    }

    private function usedColumn(string $sourceType): string
    {
        return $sourceType === 'payment_entry' ? 'advance_used' : 'credit_used';
    }
}

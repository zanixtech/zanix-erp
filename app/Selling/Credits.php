<?php

namespace App\Selling;

use App\Models\Company;
use App\Models\Document;
use App\Selling\Controllers\CustomerAdjustmentController;
use App\Selling\Controllers\PaymentEntryController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Advances and return credit used on later invoices (spec §6.1). A payment's
 * unallocated part and a return's credit left on the account both already sit
 * on the party's account, so using them on an invoice posts nothing: it only
 * lowers what the invoice still owes and what is left of the advance or credit.
 * A Customer Adjustment is either: credit to use (They Owe Less), or an amount
 * owed that credit is used on like an invoice (They Owe More).
 * Kept to the company's currency, where no exchange difference can arise.
 */
class Credits
{
    /** What the party has left to use, oldest first: [source_type, source_id, name, date, left]. */
    public function available(string $invoiceType, object $invoice): Collection
    {
        $sales = $invoiceType !== 'purchase_invoice';
        $party = $sales ? 'customer_id' : 'supplier_id';
        $currency = Company::query()->whereKey($invoice->company_id)->value('default_currency_id');

        $payments = DB::table('payment_entries')
            ->where(['company_id' => $invoice->company_id, $party => $invoice->{$party}, 'docstatus' => 1, 'payment_type' => $sales ? 'Receive' : 'Pay'])
            ->whereRaw('unallocated_amount - advance_used > 0')
            ->get(['id', 'name', 'posting_date', DB::raw('unallocated_amount - advance_used as left_amount')])
            ->map(fn ($p) => ['payment_entry', (int) $p->id, $p->name, (string) $p->posting_date, (string) $p->left_amount]);

        $kind = $sales ? 'sales_return' : 'purchase_return';
        $returns = DB::table($kind.'s')
            ->where(['company_id' => $invoice->company_id, $party => $invoice->{$party}, 'docstatus' => 1, 'currency_id' => $currency])
            ->when(! $sales, fn ($q) => $q->where('refund_mode', 'Credit on account'))
            // A purchase return's share of the tax withheld isn't the supplier's to give back.
            ->whereRaw(($left = $sales ? 'grand_total - applied_to_invoice - refunded_amount - credit_used' : 'grand_total - withheld_share - applied_to_invoice - credit_used').' > 0')
            ->get(['id', 'name', 'posting_date', DB::raw($left.' as left_amount')])
            ->map(fn ($r) => [$kind, (int) $r->id, $r->name, (string) $r->posting_date, (string) $r->left_amount]);

        $adjustments = $sales ? DB::table('customer_adjustments')
            ->where(['company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id, 'docstatus' => 1, 'direction' => CustomerAdjustmentController::LESS])
            ->whereRaw('amount - credit_used > 0')->get(['id', 'name', 'posting_date', DB::raw('amount - credit_used as left_amount')])
            ->map(fn ($a) => ['customer_adjustment', (int) $a->id, $a->name, (string) $a->posting_date, (string) $a->left_amount]) : collect();

        return $payments->concat($returns)->concat($adjustments)->sortBy(fn ($s) => $s[3].sprintf('%012d', $s[1]))->values();
    }

    /** Takes the party's advances and credit, oldest first, off what the invoice still owes. */
    public function apply(Document $invoice): Document
    {
        $type = $invoice->docType()->name;
        $row = DB::table($type.'s')->where('id', $invoice->getKey())->lockForUpdate()->first();
        $company = Company::query()->findOrFail($row->company_id);
        if (isset($row->currency_id) && (int) $row->currency_id !== (int) $company->default_currency_id) {
            throw ValidationException::withMessages(['docstatus' => __('This invoice is in another currency than the company\'s. Settle it with a Payment, which handles the exchange difference.')]);
        }
        $sources = $this->available($type, $row);
        if (bccomp((string) $row->outstanding_amount, '0', 3) <= 0 || $sources->isEmpty()) {
            throw ValidationException::withMessages(['docstatus' => __('There is nothing to use: the invoice is paid, or the :party has no advance or credit left.', ['party' => $type !== 'purchase_invoice' ? __('customer') : __('supplier')])]);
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
     * keeps to invoices in the company's currency. What a Customer Adjustment added to the debt
     * is paid in its turn, by its date. Returns how many it paid; "quiet": none is no mistake.
     */
    public function applySource(string $sourceType, int $sourceId, bool $quiet = false): int
    {
        return DB::transaction(function () use ($sourceType, $sourceId, $quiet) {
            $source = DB::table($this->table($sourceType))->where('id', $sourceId)->first();
            if (! $source || (int) $source->docstatus !== 1) {
                throw ValidationException::withMessages(['docstatus' => __('Only a submitted payment\'s credit can be used on invoices.')]);
            }
            $sales = $sourceType === 'payment_entry' ? $source->payment_type === 'Receive' : $sourceType !== 'purchase_return';
            $type = $sales ? 'sales_invoice' : 'purchase_invoice';
            $party = $sales ? 'customer_id' : 'supplier_id';
            $currency = Company::query()->whereKey($source->company_id)->value('default_currency_id');

            // Invoices first, then the payment: the same order as apply(), so the two never deadlock.
            $ids = DB::table($type.'s')
                ->where(['company_id' => $source->company_id, $party => $source->{$party}, 'docstatus' => 1, 'currency_id' => $currency])
                ->where('outstanding_amount', '>', 0)->orderBy('id')->lockForUpdate()->pluck('id');
            $raised = $sales ? DB::table('customer_adjustments')->where(['company_id' => $source->company_id, 'customer_id' => $source->customer_id, 'docstatus' => 1])
                ->where('outstanding_amount', '>', 0)->orderBy('id')->lockForUpdate()->get(['id', 'posting_date', 'outstanding_amount']) : collect();
            if ($ids->isEmpty() && $raised->isEmpty()) {
                if ($quiet) {
                    return 0;
                }
                throw ValidationException::withMessages(['docstatus' => __('There is nothing to use the credit on: the :party has no unpaid invoices in the company\'s currency.', ['party' => $sales ? __('customer') : __('supplier')])]);
            }
            $left = $this->left($sourceType, $sourceId);
            if (bccomp($left, '0', 3) <= 0) {
                throw ValidationException::withMessages(['docstatus' => __('This payment has no credit left to use.')]);
            }

            $paid = 0;
            $invoices = DB::table($type.'s')->whereIn('id', $ids)
                ->get(['id', 'posting_date', 'due_date', 'outstanding_amount'])->map(fn ($i) => ['type' => $type, 'due' => (string) ($i->due_date ?? $i->posting_date)] + (array) $i)
                ->concat($raised->map(fn ($a) => ['type' => 'customer_adjustment', 'due' => (string) $a->posting_date] + (array) $a))
                ->map(fn ($i) => (object) $i)->sortBy(fn ($i) => $i->due.$i->posting_date.sprintf('%012d', $i->id))->values();
            foreach ($invoices as $invoice) {
                if (bccomp($left, '0', 3) <= 0) {
                    break;
                }
                $amount = bccomp($left, (string) $invoice->outstanding_amount, 3) < 0 ? $left : (string) $invoice->outstanding_amount;
                DB::table('credit_allocations')->insert([
                    'parent_type' => $invoice->type, 'parent_id' => $invoice->id, 'parent_field' => 'advances',
                    'idx' => (int) DB::table('credit_allocations')->where(['parent_type' => $invoice->type, 'parent_id' => $invoice->id])->max('idx') + 1,
                    'source_type' => $sourceType, 'source_id' => $sourceId, 'source_name' => $source->name,
                    'posting_date' => now()->toDateString(), 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table($this->table($sourceType))->where('id', $sourceId)->increment($this->usedColumn($sourceType), $amount);
                self::settle($invoice->type, (int) $invoice->id, $amount);
                $left = bcsub($left, $amount, 3);
                $paid++;
            }

            return $paid;
        });
    }

    /** Whether the party has anything unpaid that this credit could be used on. */
    public function owes(string $sourceType, object $source): bool
    {
        $sales = $sourceType !== 'purchase_return';
        $open = fn (string $table, string $party) => DB::table($table)->where(['company_id' => $source->company_id, $party => $source->{$party}, 'docstatus' => 1])->where('outstanding_amount', '>', 0);
        $currency = Company::query()->whereKey($source->company_id)->value('default_currency_id');

        return $open($sales ? 'sales_invoices' : 'purchase_invoices', $sales ? 'customer_id' : 'supplier_id')->where('currency_id', $currency)->exists()
            || ($sales && $open('customer_adjustments', 'customer_id')->exists());
    }

    /** A cancelled invoice gives back the advances and credit it used. */
    public function releaseInvoice(string $invoiceType, int $invoiceId): void
    {
        foreach (DB::table('credit_allocations')->where(['parent_type' => $invoiceType, 'parent_id' => $invoiceId])->get() as $allocation) {
            DB::table($this->table($allocation->source_type))->where('id', $allocation->source_id)->decrement($this->usedColumn($allocation->source_type), $allocation->source_amount ?? $allocation->amount);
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
        if ($invoiceType === 'customer_adjustment') {
            DB::table('customer_adjustments')->where('id', $invoiceId)->decrement('outstanding_amount', $amount);

            return;
        }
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

        if ($sourceType === 'customer_adjustment') {
            return bcsub((string) $source->amount, (string) $source->credit_used, 3);
        }

        return $sourceType === 'payment_entry'
            ? bcsub((string) $source->unallocated_amount, (string) $source->advance_used, 3)
            : bcsub(bcsub(bcsub((string) $source->grand_total, (string) ($source->withheld_share ?? '0'), 3), bcadd((string) $source->applied_to_invoice, (string) ($source->refunded_amount ?? '0'), 3), 3), (string) $source->credit_used, 3);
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

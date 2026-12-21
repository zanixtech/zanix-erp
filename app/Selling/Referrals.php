<?php

namespace App\Selling;

use App\Accounting\GeneralLedger;
use App\Inventory\InventoryDocTypes;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Referral codes (spec §6.3): a code given at sale time takes its discount off
 * the whole invoice (after every other discount), and the code's owner may
 * earn a reward: a product, a fixed amount, a % of the sale, or an amount a
 * manager decides later. Money rewards are an expense owed until paid.
 */
class Referrals
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
    ) {}

    public function find(?string $code, ?int $companyId): ?object
    {
        return filled($code) && $companyId
            ? DB::table('referral_codes')->whereRaw('lower(code) = ?', [mb_strtolower(trim($code))])->where('company_id', $companyId)->first()
            : null;
    }

    /** Why the code can't be used on this invoice, or null. */
    public function error(string $code, ?object $referral, string $date, ?int $invoiceId): ?string
    {
        return match (true) {
            ! $referral => __('There is no referral code ":code" in this company. Check the spelling.', ['code' => $code]),
            ! $referral->is_enabled => __('Referral code :code is switched off.', ['code' => $referral->code]),
            ($referral->valid_from && $date < $referral->valid_from) || ($referral->valid_upto && $date > $referral->valid_upto) => __('Referral code :code is valid from :from until :until.', ['code' => $referral->code, 'from' => $referral->valid_from ?? '…', 'until' => $referral->valid_upto ?? '…']),
            $referral->usage_limit !== null && $this->used($referral->id, $invoiceId) >= (int) $referral->usage_limit => __('Referral code :code has already been used :count times, its limit.', ['code' => $referral->code, 'count' => $referral->usage_limit]),
            default => null,
        };
    }

    /** The discount off a total (the invoice's lines after their own discounts). */
    public function discount(?object $referral, string $total, string $rate = '1'): string
    {
        if (! $referral || ! Decimal::is($referral->discount_value) || bccomp($total, '0', 3) <= 0) {
            return '0.000';
        }
        // A fixed amount is in the company's currency: in the invoice's, it is that amount at the invoice's rate.
        $discount = $referral->discount_type === 'Amount'
            ? (Decimal::is($rate) && bccomp($rate, '0', 9) > 0 ? bcadd(bcdiv((string) $referral->discount_value, $rate, 9), '0.0005', 3) : bcadd((string) $referral->discount_value, '0', 3))
            : bcadd(bcdiv(bcmul($total, (string) $referral->discount_value, 9), '100', 9), '0.0005', 3);

        return bccomp($discount, $total, 3) > 0 ? $total : $discount;
    }

    public function used(int $referralId, ?int $exceptInvoiceId = null): int
    {
        return DB::table('sales_invoices')->where(['referral_code_id' => $referralId, 'docstatus' => 1])
            ->when($exceptInvoiceId, fn ($q) => $q->where('id', '!=', $exceptInvoiceId))->count();
    }

    /** On submit: the usage limit checked under a lock, and the owner's reward recorded (money rewards posted as owed). */
    public function onSubmit(Document $invoice): void
    {
        if (! $invoice->referral_code_id) {
            return;
        }
        $referral = DB::table('referral_codes')->where('id', $invoice->referral_code_id)->lockForUpdate()->first();
        if ($error = $this->error((string) $invoice->referral_code, $referral, $invoice->posting_date->toDateString(), (int) $invoice->getKey())) {
            throw ValidationException::withMessages(['referral_code' => $error]);
        }
        if ($referral->reward_type === 'None') {
            return;
        }
        $base = bcmul((string) $invoice->net_total, (string) ($invoice->conversion_rate ?: '1'), 9);
        $amount = match ($referral->reward_type) {
            'Fixed Amount' => (string) $referral->reward_amount,
            'Percent of Sales' => bcadd(bcdiv(bcmul($base, (string) $referral->reward_percent, 9), '100', 9), '0.0005', 3),
            default => null,
        };
        $reward = Document::for(DocType::named('referral_reward'));
        $reward->forceFill([
            'name' => 'REF-'.$invoice->name, 'company_id' => $invoice->company_id, 'referral_code_id' => $referral->id, 'sales_invoice_id' => $invoice->getKey(),
            'sales_invoice' => $invoice->name, 'posting_date' => $invoice->posting_date->toDateString(), 'reward_type' => $referral->reward_type, 'amount' => $amount,
            'item_id' => $referral->reward_type === 'Product' ? $referral->reward_item_id : null, 'qty' => $referral->reward_type === 'Product' ? $referral->reward_qty : null,
            'status' => match ($referral->reward_type) {
                'Product' => 'To Give', 'Decided Later' => 'Pending', default => 'Owed'
            },
        ])->save();
        if ($amount !== null) {
            $this->owe($reward, $referral, $amount);
        }
    }

    public function beforeCancel(Document $invoice): void
    {
        $settled = DB::table('referral_rewards')->where('sales_invoice_id', $invoice->getKey())->whereIn('status', ['Paid', 'Given'])->value('name');
        if ($settled) {
            throw ValidationException::withMessages(['docstatus' => __('The referral reward :reward was already paid or given. Settle that with the code\'s owner first; the invoice can\'t be cancelled after.', ['reward' => $settled])]);
        }
    }

    public function onCancel(Document $invoice): void
    {
        foreach (Document::for(DocType::named('referral_reward'))->newQuery()->where('sales_invoice_id', $invoice->getKey())->where('status', '!=', 'Cancelled')->get() as $reward) {
            $this->ledger->reverse($reward, auth()->user());
            $reward->forceFill(['status' => 'Cancelled'])->save();
        }
    }

    /** "Decided later": a manager sets the amount; it is then owed. */
    public function setAmount(Document $reward, string $amount): Document
    {
        $this->expect($reward, 'Pending');
        if (! Decimal::is($amount) || bccomp($amount, '0', 3) <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount more than 0.')]);
        }
        DB::transaction(function () use ($reward, $amount) {
            $reward->forceFill(['amount' => bcadd($amount, '0', 3), 'status' => 'Owed'])->save();
            $this->owe($reward, DB::table('referral_codes')->find($reward->referral_code_id), (string) $reward->amount);
        });

        return $reward->refresh();
    }

    /** The owed money is paid out of a cash or bank account. */
    public function pay(Document $reward, int $accountId, string $date): Document
    {
        $this->expect($reward, 'Owed');
        $referral = DB::table('referral_codes')->find($reward->referral_code_id);
        $company = Company::query()->findOrFail($reward->company_id);
        DB::transaction(function () use ($reward, $referral, $company, $accountId, $date) {
            $this->ledger->post($reward, $company->id, $date, [
                ['account_id' => (int) $referral->payable_account_id, 'debit' => (string) $reward->amount, 'credit' => '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Referral reward paid')],
                ['account_id' => $accountId, 'debit' => '0', 'credit' => (string) $reward->amount, 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Referral reward paid')],
            ], auth()->user());
            $reward->forceFill(['status' => 'Paid', 'settled_date' => $date])->save();
        });

        return $reward->refresh();
    }

    /** A product reward leaves stock like a free issue, charged to the reward expense. */
    public function give(Document $reward, int $warehouseId, string $date, ?User $user = null): Document
    {
        $this->expect($reward, 'To Give');
        $referral = DB::table('referral_codes')->find($reward->referral_code_id);

        return DB::transaction(function () use ($reward, $referral, $warehouseId, $date, $user) {
            $entry = $this->documents->submit($this->documents->create(DocType::named('stock_entry'), [
                'stock_entry_type' => InventoryDocTypes::ISSUE, 'company_id' => $reward->company_id, 'posting_date' => $date,
                'items' => [['item_id' => $reward->item_id, 'qty' => (string) $reward->qty, 's_warehouse_id' => $warehouseId, 'expense_account_id' => $referral->expense_account_id]],
            ], $user), $user);
            $reward->forceFill(['status' => 'Given', 'settled_date' => $date, 'stock_entry' => $entry->name])->save();

            return $reward->refresh();
        });
    }

    private function owe(Document $reward, object $referral, string $amount): void
    {
        $company = Company::query()->findOrFail($reward->company_id);
        $this->ledger->post($reward, $company->id, $reward->posting_date->toDateString(), [
            ['account_id' => (int) $referral->expense_account_id, 'debit' => $amount, 'credit' => '0', 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Referral reward :code', ['code' => $referral->code])],
            ['account_id' => (int) $referral->payable_account_id, 'debit' => '0', 'credit' => $amount, 'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Referral reward :code', ['code' => $referral->code])],
        ], auth()->user());
    }

    private function expect(Document $reward, string $status): void
    {
        if ($reward->status !== $status) {
            throw ValidationException::withMessages(['status' => __('Reward :reward is :status, so this can\'t be done.', ['reward' => $reward->name, 'status' => __($reward->status)])]);
        }
    }
}

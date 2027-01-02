<?php

namespace App\Selling;

use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\Document;
use App\Models\GlEntry;
use App\Models\User;
use App\Permissions\SecurityLog;
use App\Printing\Money;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Discount and refund controls (spec §6.3): a maximum discount per role,
 * credit limits per customer, and refunds; going past them needs a manager's
 * approval PIN, and every approval is logged.
 */
class Approvals
{
    /** The biggest discount a user may give without approval; null = no limit (administrators, or any role without a limit). */
    public function maxDiscount(User $user): ?string
    {
        if ($user->is_admin) {
            return null;
        }
        $limits = DB::table('roles')->join('role_user', 'role_user.role_id', '=', 'roles.id')->where('role_user.user_id', $user->id)->pluck('roles.max_discount');
        if ($limits->isEmpty() || $limits->contains(null)) {
            return null;
        }

        return (string) $limits->map(fn ($l) => (string) $l)->sort(fn ($a, $b) => bccomp($a, $b, 9))->last();
    }

    public function canApprove(User $user): bool
    {
        return $user->is_admin || DB::table('roles')->join('role_user', 'role_user.role_id', '=', 'roles.id')
            ->where(['role_user.user_id' => $user->id, 'roles.can_approve' => true])->exists();
    }

    /**
     * Sets a manager's approval PIN, after checking their password; no two managers share a PIN, so approvals name the right person.
     *
     * @throws ValidationException keyed by field (password, pin, pin_confirmation)
     */
    public function setPin(User $user, array $data): void
    {
        Validator::make($data, [
            'password' => ['required', 'string'],
            'pin' => ['required', 'regex:/^\d{4,8}$/'],
            'pin_confirmation' => ['required', 'same:pin'],
        ], ['pin.regex' => __('The PIN is 4 to 8 digits.'), 'pin_confirmation.same' => __('The two PINs are different.')],
            ['password' => __('Your password'), 'pin' => __('New PIN'), 'pin_confirmation' => __('New PIN again')])->validate();

        if (! Hash::check($data['password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => __('That isn\'t your password.')]);
        }
        $taken = User::query()->whereKeyNot($user->id)->whereNotNull('approval_pin')->get()->contains(fn (User $other) => Hash::check($data['pin'], $other->approval_pin));
        if ($taken) {
            throw ValidationException::withMessages(['pin' => __('Choose another PIN; this one is already used by someone else.')]);
        }

        $user->forceFill(['approval_pin' => Hash::make($data['pin'])])->save();
        app(SecurityLog::class)->record(SecurityLog::APPROVAL_PIN_SET, [], $user);
    }

    /** The manager whose PIN this is, if any. */
    public function approverFor(string $pin): ?User
    {
        foreach (User::query()->where('is_active', true)->whereNotNull('approval_pin')->get() as $user) {
            if (Hash::check($pin, $user->approval_pin) && $this->canApprove($user)) {
                return $user;
            }
        }

        return null;
    }

    /**
     * What on this document needs a manager's approval.
     *
     * @param  Collection<int, object>|null  $rows  its lines, for a document that isn't saved yet
     * @return list<string>
     */
    public function needed(Document $document, User $user, ?Collection $rows = null): array
    {
        $type = $document->docType()->name;
        $reasons = [];

        $limit = $this->maxDiscount($user);
        // A discount on the whole document (its own, a referral code) counts on every line (spec §6.3 assumption).
        $whole = bcadd((string) ($document->referral_discount ?? '0'), (string) ($document->discount_amount ?? '0'), 3);
        $referral = bccomp((string) ($document->total ?? '0'), '0', 3) > 0 && bccomp($whole, '0', 3) > 0
            ? bcdiv(bcmul($whole, '100', 9), (string) $document->total, 9) : '0';
        if ($limit !== null && $type !== 'sales_return') {
            foreach (($rows ?? app(DocumentService::class)->rows($document, 'items'))->values() as $i => $row) {
                if (! empty($row->is_free_item)) {
                    continue; // given by a pricing rule
                }
                // A pricing rule's discount is the company's own offer; only what the user adds on top counts.
                $discount = bcsub($this->discount($row), (string) ($row->rule_discount ?? '0') ?: '0', 9);
                // Goods the user gives free on the line are a discount too: 1 free with 9 sold is 10% off.
                $free = self::freeStockQty($row);
                $sold = (string) ($row->stock_qty ?? '0') ?: '0';
                if (bccomp($free, '0', 6) > 0 && bccomp($sold, '0', 6) > 0) {
                    $discount = bcsub('100', bcdiv(bcmul(bcsub('100', $discount, 9), $sold, 12), bcadd($sold, $free, 6), 9), 9);
                }
                $discount = bcadd($discount, $referral, 9);
                if (bccomp($discount, $limit, 3) > 0) {
                    $reasons[] = __('Row :n: a :discount% discount is more than your :limit% limit.', ['n' => $i + 1, 'discount' => self::pct($discount), 'limit' => self::pct($limit)]);
                }
            }
        }

        if (in_array($type, ['sales_order', 'sales_invoice'], true) && ($over = $this->overCredit($document))) {
            $reasons[] = $over;
        }

        if ($type === 'sales_return' && $document->without_receipt) {
            $reasons[] = __('The customer has no receipt.');
        }
        if ($type === 'sales_return' && $document->refund_mode === 'Refund' && bccomp($refund = $this->refund($document), '0', 3) > 0) {
            $reasons[] = __('A refund of :amount is paid back.', ['amount' => Money::format($refund, (int) (Company::query()->find($document->company_id)?->defaultCurrency?->fraction_digits ?? 0))]);
        }

        return $reasons;
    }

    /** What a line gives free by hand, in the item's stock unit. */
    public static function freeStockQty(object $row): string
    {
        if (! Decimal::is($row->free_qty ?? null) || bccomp((string) $row->free_qty, '0', 6) <= 0) {
            return '0';
        }
        $uom = ($row->free_uom_id ?? null) ?: ($row->uom_id ?? null);
        $factor = (int) $uom === (int) ($row->uom_id ?? 0) ? (string) ($row->conversion_factor ?? '1')
            : (string) (DB::table('item_uoms')->where(['parent_type' => 'item', 'parent_id' => $row->item_id, 'uom_id' => $uom])->value('conversion_factor') ?? '1');

        return bcmul((string) $row->free_qty, $factor ?: '1', 6);
    }

    /** Cash a refund pays back: what the invoice still owes is lowered first (ReturnController::onSubmit). */
    private function refund(Document $return): string
    {
        $owed = $return->return_against_id ? (string) (DB::table('sales_invoices')->where('id', $return->return_against_id)->value('outstanding_amount') ?? '0') : '0';
        $left = bcsub((string) $return->grand_total, bccomp($owed, '0', 3) > 0 ? $owed : '0', 3);

        return bccomp($left, '0', 3) > 0 ? $left : '0';
    }

    /** The line's discount in %: the one typed, or what a lower rate than the price list gives. */
    public function discount(object $row): string
    {
        $typed = Decimal::is($row->discount_percentage ?? null) ? (string) $row->discount_percentage : '0';
        $plr = (string) ($row->price_list_rate ?? '0');
        $whole = bcmul(Decimal::is($row->qty ?? null) ? (string) $row->qty : '0', $plr ?: '0', 9);
        if (Decimal::is($row->discount_amount ?? null) && bccomp((string) $row->discount_amount, '0', 3) > 0 && bccomp($whole, '0', 9) > 0) {
            return bcdiv(bcmul((string) $row->discount_amount, '100', 9), $whole, 9); // off the row's total
        }
        $implied = bccomp($plr, '0', 3) > 0 && $row->rate !== null && bccomp((string) $row->rate, $plr, 3) < 0
            ? bcdiv(bcmul(bcsub($plr, (string) $row->rate, 9), '100', 9), $plr, 9) : '0';

        return bccomp($typed, $implied, 9) >= 0 ? $typed : $implied;
    }

    /** "Over the credit limit" when what the customer owes plus this document is more than their limit for the company. */
    private function overCredit(Document $document): ?string
    {
        $limit = DB::table('customer_credit_limits')->where(['parent_type' => 'customer', 'parent_id' => $document->customer_id, 'company_id' => $document->company_id])->value('credit_limit');
        if ($limit === null) {
            return null;
        }
        $company = Company::query()->find($document->company_id);
        $owed = GlEntry::query()->where(['company_id' => $document->company_id, 'party_type' => 'customer', 'party_id' => $document->customer_id, 'is_cancelled' => false])
            ->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
        $after = bcadd(bcadd((string) $owed, '0', 3), (string) $document->base_grand_total, 3);
        // What is paid now never becomes owed (the invoice's "paid now", or what the till took).
        if (filled($document->pos_paid_amount ?? null)) {
            $after = bcsub($after, bcmul((string) $document->pos_paid_amount, (string) $document->conversion_rate, 3), 3);
        } elseif ($document->paid_now_method_id ?? null) {
            // An instalment sale takes only its down payment now (InvoiceController::payNow).
            $now = filled($document->paid_now_amount) ? (string) $document->paid_now_amount : ($document->instalment_count ? (string) ($document->down_payment ?? '0') : null);
            $paid = $now !== null ? bcmul($now, (string) $document->conversion_rate, 3) : (string) $document->base_grand_total;
            $after = bcsub($after, $paid, 3);
        }

        return bccomp($after, (string) $limit, 3) > 0
            ? __('The customer would owe :after :currency, over their credit limit of :limit.', [
                'after' => Money::format($after, (int) ($company?->defaultCurrency?->fraction_digits ?? 0)), 'currency' => $company?->defaultCurrency?->code,
                'limit' => Money::format((string) $limit, (int) ($company?->defaultCurrency?->fraction_digits ?? 0)),
            ])
            : null;
    }

    private static function pct(string $value): string
    {
        $value = bcadd($value, '0', 2);

        return rtrim(rtrim($value, '0'), '.');
    }
}

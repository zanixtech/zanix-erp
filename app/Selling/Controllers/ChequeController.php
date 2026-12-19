<?php

namespace App\Selling\Controllers;

use App\Accounting\GeneralLedger;
use App\Forms\Input;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Post-dated cheques received and issued (spec §6.1). A cheque comes from a
 * Payment line with a cheque number and waits in the company's cheques
 * account. Clearing moves it into the bank; a bounce cancels its payment, so
 * the invoices it paid are owed again.
 */
class ChequeController extends DocumentController
{
    public const IN_HAND = 'In Hand';

    public function __construct(
        private readonly DocumentService $documents,
        private readonly GeneralLedger $ledger,
    ) {}

    public function validate(array $data, ?Document $existing): void
    {
        if (! $existing) {
            throw ValidationException::withMessages(['cheque_no' => __('Cheques are made from payments: enter the cheque number on a row of the Payment\'s money.')]);
        }
    }

    /** One cheque per payment line with a cheque number, when the payment is submitted. */
    public static function createFor(Document $payment): void
    {
        $receive = $payment->payment_type === 'Receive';
        foreach (app(DocumentService::class)->rows($payment, 'lines') as $line) {
            if (blank($line->cheque_no)) {
                continue;
            }
            Document::for(DocType::named('cheque'))->forceFill([
                'name' => $payment->name.'-'.$line->idx, 'company_id' => $payment->company_id, 'direction' => $receive ? 'Received' : 'Issued',
                'cheque_no' => $line->cheque_no, 'cheque_date' => $line->cheque_date, 'cheque_bank' => $line->cheque_bank,
                'customer_id' => $payment->customer_id, 'supplier_id' => $payment->supplier_id, 'amount' => $line->amount,
                'payment_entry_id' => $payment->getKey(), 'payment_line_id' => $line->getKey(), 'payment_method_id' => $line->payment_method_id, 'status' => self::IN_HAND,
            ])->save();
        }
    }

    /** A cancelled payment cancels its cheques, undoing a clearing. */
    public function cancelFor(Document $payment, string $status = 'Cancelled'): void
    {
        foreach (Document::for(DocType::named('cheque'))->newQuery()->where('payment_entry_id', $payment->getKey())->get() as $cheque) {
            if ($cheque->status === 'Cleared') {
                $this->ledger->reverse($cheque, auth()->user());
            }
            $cheque->forceFill(['status' => $status])->save();
        }
    }

    public function clear(Document $cheque, User $user, string $date): Document
    {
        // Read again under a lock: two clicks must not clear (and post) it twice.
        $cheque->status = (string) DB::table('cheques')->where('id', $cheque->getKey())->lockForUpdate()->value('status');
        if ($cheque->status !== self::IN_HAND) {
            throw ValidationException::withMessages(['status' => __('Cheque :no is :status; only a cheque in hand can clear.', ['no' => $cheque->cheque_no, 'status' => __($cheque->status)])]);
        }
        $company = Company::query()->findOrFail($cheque->company_id);
        $bank = (int) DB::table('payment_methods')->where('id', $cheque->payment_method_id)->value('account_id');
        $amount = (string) $cheque->amount;
        $received = $cheque->direction === 'Received';
        $waiting = (int) ($received ? $company->cheques_received_account_id : $company->cheques_issued_account_id);
        $line = fn (int $account, bool $debit) => ['account_id' => $account, 'debit' => $debit ? $amount : '0', 'credit' => $debit ? '0' : $amount,
            'cost_center_id' => $company->default_cost_center_id, 'remarks' => __('Cheque :no cleared', ['no' => $cheque->cheque_no])];

        DB::transaction(function () use ($cheque, $company, $date, $user, $line, $bank, $waiting, $received) {
            $this->ledger->post($cheque, $company->id, $date, [$line($received ? $bank : $waiting, true), $line($received ? $waiting : $bank, false)], $user);
            $cheque->forceFill(['status' => 'Cleared', 'cleared_date' => $date])->save();
        });

        return $cheque->refresh();
    }

    public function bounce(Document $cheque, User $user): Document
    {
        $payment = Document::for(DocType::named('payment_entry'))->findOrFail($cheque->payment_entry_id);
        if ($this->documents->rows($payment, 'lines')->count() > 1) {
            throw ValidationException::withMessages(['status' => __('Payment :payment also has other money, so it can\'t be cancelled for this cheque alone. Cancel the payment, amend it without the cheque, and submit it again.', ['payment' => $payment->name])]);
        }
        DB::transaction(function () use ($payment, $cheque, $user) {
            $this->documents->cancel($payment, $user);
            $cheque->refresh()->forceFill(['status' => 'Bounced'])->save();
        });

        return $cheque->refresh();
    }

    public function actions(): array
    {
        $payments = fn () => DocType::named('payment_entry');

        return [
            new DocumentAction('clearCheque', __('Cleared'), 'heroicon-o-check-badge',
                fn (Document $d, User $u) => $d->status === self::IN_HAND && app(Permissions::class)->can($u, $payments(), PermissionType::Submit),
                fn (Document $d, User $u, array $data) => $this->clear($d, $u, Carbon::parse($data['cleared_date'])->toDateString()),
                __('The cheque cleared: the money is now in the bank account.'),
                form: [Input::date('cleared_date', __('Cleared on'))->required()->default(now()->toDateString())]),
            new DocumentAction('bounceCheque', __('Bounced'), 'heroicon-o-x-circle',
                fn (Document $d, User $u) => in_array($d->status, [self::IN_HAND, 'Cleared'], true) && app(Permissions::class)->can($u, $payments(), PermissionType::Cancel),
                fn (Document $d, User $u) => $this->bounce($d, $u),
                __('The cheque bounced: its payment was cancelled, so what it paid is owed again.')),
        ];
    }
}

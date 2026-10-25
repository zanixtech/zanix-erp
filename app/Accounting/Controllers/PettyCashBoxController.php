<?php

namespace App\Accounting\Controllers;

use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A petty cash box (spec §6.1): a small cash box per employee or branch, on its own cash account. */
class PettyCashBoxController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $account = Account::query()->find($data['account_id'] ?? null);
        if (! $account || $account->company_id !== (int) $data['company_id'] || $account->is_group || $account->root_type !== 'Asset') {
            throw ValidationException::withMessages(['account_id' => __('Choose a cash account of this company (not a group) for this box alone.')]);
        }
        $taken = DB::table('petty_cash_boxes')->where('account_id', $account->id)->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->value('box_name');
        if ($taken) {
            throw ValidationException::withMessages(['account_id' => __('Box :box already uses this account. Each box needs its own cash account.', ['box' => $taken])]);
        }
        if (filled($data['float_amount'] ?? null) && bccomp((string) $data['float_amount'], '0', 3) < 0) {
            throw ValidationException::withMessages(['float_amount' => __('The float can\'t be negative.')]);
        }
    }

    /** What is in the box now. */
    public static function balance(int $accountId): string
    {
        return bcadd((string) DB::table('gl_entries')->where(['account_id' => $accountId, 'is_cancelled' => false])->sum(DB::raw('debit - credit')), '0', 3);
    }

    public function actions(): array
    {
        return [new DocumentAction('topUp', __('Top up'), 'heroicon-o-banknotes',
            fn (Document $d, User $u) => $d->is_enabled && app(Permissions::class)->can($u, DocType::named('journal_entry'), PermissionType::Create),
            fn (Document $d, User $u, array $data) => $this->topUp($d, $u, (int) $data['source_account_id'], (string) $data['amount']),
            __('A draft journal entry moves the money into the box. Check it, then submit it when the cash is handed over.'),
            form: fn (Document $d) => [
                Select::make('source_account_id')->label(__('From'))->required()->searchable()
                    ->options(Account::query()->where(['company_id' => $d->company_id, 'is_group' => false])->whereIn('account_type', ['Cash', 'Bank'])
                        ->where('id', '!=', $d->account_id)->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all()),
                TextInput::make('amount')->label(__('Amount'))->required()->numeric()->minValue(0.001)
                    ->default(filled($d->float_amount) && bccomp(($short = bcsub((string) $d->float_amount, self::balance((int) $d->account_id), 3)), '0', 3) > 0 ? $short : null)
                    ->helperText(__('Filled with what brings the box back to its float.')),
            ],
        )];
    }

    /** A draft journal entry from the main cash or bank into the box. */
    public function topUp(Document $box, User $user, int $sourceAccountId, string $amount): Document
    {
        return app(DocumentService::class)->create(DocType::named('journal_entry'), [
            'company_id' => $box->company_id, 'posting_date' => now()->toDateString(), 'entry_type' => 'Cash Entry',
            'title' => __('Top up :box', ['box' => $box->box_name]),
            'accounts' => [
                ['account_id' => $box->account_id, 'debit_in_account_currency' => $amount, 'credit_in_account_currency' => '0', 'cost_center_id' => $box->cost_center_id],
                ['account_id' => $sourceAccountId, 'debit_in_account_currency' => '0', 'credit_in_account_currency' => $amount, 'cost_center_id' => $box->cost_center_id],
            ],
        ], $user);
    }
}

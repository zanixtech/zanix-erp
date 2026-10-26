<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\Referrals;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A referral reward (spec §6.3), made when a referred invoice is submitted; settled from here. */
class ReferralRewardController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        if (! $existing) {
            throw ValidationException::withMessages(['referral_code_id' => __('Rewards are made by referred invoices. Enter the referral code on a sales invoice.')]);
        }
    }

    public function actions(): array
    {
        $can = fn (User $u) => app(Permissions::class)->can($u, DocType::named('payment_entry'), PermissionType::Submit);
        $date = DatePicker::make('date')->label(__('Date'))->required()->default(now()->toDateString());

        return [
            new DocumentAction('setRewardAmount', __('Set amount'), 'heroicon-o-pencil-square',
                fn (Document $d, User $u) => $d->status === 'Pending' && $can($u),
                fn (Document $d, User $u, array $data) => app(Referrals::class)->setAmount($d, (string) $data['amount']),
                __('The reward is now owed to the code\'s owner.'),
                form: [TextInput::make('amount')->label(__('Amount'))->required()->numeric()->minValue(0.001)]),
            new DocumentAction('payReward', __('Pay'), 'heroicon-o-banknotes',
                fn (Document $d, User $u) => $d->status === 'Owed' && $can($u),
                fn (Document $d, User $u, array $data) => app(Referrals::class)->pay($d, (int) $data['account_id'], Carbon::parse($data['date'])->toDateString()),
                __('The reward was paid.'),
                form: fn (Document $d) => [
                    Select::make('account_id')->label(__('Paid from'))->required()->searchable()
                        ->options(Account::query()->where(['company_id' => $d->company_id, 'is_group' => false])->whereIn('account_type', ['Cash', 'Bank'])->orderBy('account_number')->get()
                            ->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all()),
                    $date,
                ]),
            new DocumentAction('giveReward', __('Give product'), 'heroicon-o-gift',
                fn (Document $d, User $u) => $d->status === 'To Give' && app(Permissions::class)->can($u, DocType::named('stock_entry'), PermissionType::Submit),
                fn (Document $d, User $u, array $data) => app(Referrals::class)->give($d, (int) $data['warehouse_id'], Carbon::parse($data['date'])->toDateString(), $u),
                __('The product left stock as a free issue, charged to the reward expense.'),
                form: fn (Document $d) => [
                    Select::make('warehouse_id')->label(__('From warehouse'))->required()->searchable()
                        ->options(DB::table('warehouses')->where(['company_id' => $d->company_id, 'is_group' => false, 'is_transit' => false])->orderBy('warehouse_name')->pluck('warehouse_name', 'id')->all()),
                    $date,
                ]),
        ];
    }
}

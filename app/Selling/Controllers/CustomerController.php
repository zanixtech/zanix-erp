<?php

namespace App\Selling\Controllers;

use App\Accounting\AccountUse;
use App\Dashboard\HomeFigures;
use App\Documents\DocumentUrls;
use App\Forms\Input;
use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Notices\Notice;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Portal\PortalInvites;
use App\Selling\CustomerNotes;
use App\Selling\PartyAccounts;
use App\Selling\Territories;
use App\Support\Decimal;
use App\Support\Phones;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Customers (spec §6.3), with a credit limit and a receivable account per company. */
class CustomerController extends DocumentController
{
    /**
     * A new customer, or one moved to another territory, gets the territory's receivable
     * account in each company where the territory has one (as NLD's ERPNext did).
     */
    public function prepare(array $data): array
    {
        $data = parent::prepare($data);
        if (blank($data['territory_id'] ?? null)) {
            return $data;
        }
        $before = filled($data['id'] ?? null) ? DB::table('customers')->where('id', $data['id'])->value('territory_id') : null;
        $moved = filled($data['id'] ?? null) && (int) $before !== (int) $data['territory_id'];
        $rows = array_values($data['accounts'] ?? []);
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $account = PartyAccounts::territory((int) $companyId, (int) $data['territory_id'])?->receivable_account_id;
            if (! $account) {
                continue;
            }
            $at = collect($rows)->search(fn ($r) => (int) ($r['company_id'] ?? 0) === (int) $companyId);
            if ($at === false) {
                $rows[] = ['company_id' => (int) $companyId, 'receivable_account_id' => (int) $account];
            } elseif ($moved) {
                $rows[$at]['receivable_account_id'] = (int) $account;
            }
        }
        $data['accounts'] = $rows;

        return $data;
    }

    /** Given a territory, the customer's documents saved without one take it (a territory chosen on a document is kept). */
    public function afterSave(Document $document, bool $created): void
    {
        if (! $created && filled($document->getAttribute('territory_id'))) {
            Territories::fillFromCustomers((int) $document->getKey());
        }
    }

    public function beforeDelete(Document $document, ?User $user): void
    {
        app(CustomerNotes::class)->forget((int) $document->getKey());
    }

    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $seen = [];
        foreach ($data['credit_limits'] ?? [] as $i => $row) {
            $company = (int) ($row['company_id'] ?? 0);
            if (isset($seen[$company])) {
                $errors["credit_limits.{$i}.company_id"] = __('Row :n: this company already has a limit in row :first.', ['n' => $i + 1, 'first' => $seen[$company]]);
            }
            $seen[$company] = $i + 1;
            if (Decimal::is($row['credit_limit'] ?? null) && bccomp((string) $row['credit_limit'], '0', 3) < 0) {
                $errors["credit_limits.{$i}.credit_limit"] = __('Row :n: a credit limit can\'t be negative (leave it empty for unlimited).', ['n' => $i + 1]);
            }
        }

        $seen = [];
        foreach ($data['accounts'] ?? [] as $i => $row) {
            $company = (int) ($row['company_id'] ?? 0);
            if (isset($seen[$company])) {
                $errors["accounts.{$i}.company_id"] = __('Row :n: this company already has an account in row :first.', ['n' => $i + 1, 'first' => $seen[$company]]);
            }
            $seen[$company] = $i + 1;
            $account = DB::table('accounts')->find($row['receivable_account_id'] ?? null);
            if ($account && ((int) $account->company_id !== $company || $account->is_group)) {
                $errors["accounts.{$i}.receivable_account_id"] = __('Row :n: choose an account of that company that isn\'t a group, e.g. its Debtors account.', ['n' => $i + 1]);
            } elseif ($account && AccountUse::isForeign((int) $account->id) && ! $this->hasAccount($data, $existing, $company, (int) $account->id)) {
                $errors["accounts.{$i}.receivable_account_id"] = __('Row :n: this account is kept in another currency. Choose one in the company\'s currency: invoices in any currency are posted to it at their exchange rate.', ['n' => $i + 1]);
            }
        }

        // A location for check-ins (Hunar, 2026-12-28): both numbers, on the earth, or neither.
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        if (filled($lat) !== filled($lng)) {
            $errors[filled($lat) ? 'longitude' : 'latitude'] = __('Enter both the latitude and the longitude, or neither.');
        } elseif (filled($lat) && (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180)) {
            $errors['latitude'] = __('That isn\'t a place on the map: latitude goes from -90 to 90 and longitude from -180 to 180, e.g. 36.191 and 44.009 for Erbil.');
        }

        if ($error = $this->phoneError($data, $existing)) {
            $errors['phone'] = $error;
        }

        if (filled($data['linked_supplier_id'] ?? null)) {
            $other = DB::table('customers')->where('linked_supplier_id', $data['linked_supplier_id'])->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->value('customer_name');
            if ($other) {
                $errors['linked_supplier_id'] = __('This supplier is already linked to customer :customer. A supplier can be linked to one customer only.', ['customer' => $other]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Set before accounts in another currency were refused: on the customer already, or given by their territory. */
    private function hasAccount(array $data, ?Document $existing, int $companyId, int $accountId): bool
    {
        return ($existing && DB::table('customer_accounts')->where(['parent_type' => 'customer', 'parent_id' => $existing->getKey(), 'company_id' => $companyId, 'receivable_account_id' => $accountId])->exists())
            || (int) PartyAccounts::territory($companyId, filled($data['territory_id'] ?? null) ? (int) $data['territory_id'] : null)?->receivable_account_id === $accountId;
    }

    /**
     * Each customer has a phone of their own (Hunar, 2026-12-20): required
     * (on a new customer, and on an old one the next time it is saved) and
     * not another customer's, however it is written. The till's walk-in
     * customer, ticked "Walk-in (no phone)", may have none.
     */
    private function phoneError(array $data, ?Document $existing): ?string
    {
        if (blank($data['phone'] ?? null)) {
            return filter_var($data['is_walk_in'] ?? false, FILTER_VALIDATE_BOOLEAN) ? null
                : __('Phone is required: enter the customer\'s number. Only the till\'s walk-in customer can go without one; for it, tick "Walk-in (no phone)".');
        }
        $key = Phones::key((string) $data['phone']);
        if ($key === null) {
            return __('Type the phone number with its digits, e.g. 0750 123 4567.');
        }
        $other = DB::table('customers')
            ->whereRaw(Phones::sqlKey('phone').' = ?', [$key])
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))
            ->orderBy('id')->first(['name', 'customer_name', 'phone']);

        return $other ? __(':phone is already the phone of :customer (:id). Each customer needs their own number: check the number, or open :id instead of adding the customer again.', [
            'phone' => $other->phone, 'customer' => $other->customer_name, 'id' => $other->name,
        ]) : null;
    }

    public function actions(): array
    {
        return [new DocumentAction('adjustBalance', __('Adjust Balance'), 'heroicon-o-banknotes',
            fn (Document $d, User $u) => (new HomeFigures($u))->company() !== null
                && app(Permissions::class)->can($u, DocType::named('customer_adjustment'), PermissionType::Create)
                && app(Permissions::class)->can($u, DocType::named('customer_adjustment'), PermissionType::Submit),
            fn (Document $d, User $u, array $data) => $this->adjustBalance($d, $u, $data),
            __('Balance adjusted. It is on the customer\'s statement.'),
            form: fn (Document $d) => $this->adjustmentForm($d),
        ), new DocumentAction('inviteToPortal', __('Invite to portal'), 'heroicon-o-user-plus',
            fn (Document $d, User $u) => (bool) $d->is_enabled && app(Permissions::class)->can($u, DocType::named('customer'), PermissionType::Write),
            function (Document $d, User $u, array $data) {
                $result = app(PortalInvites::class)->invite((int) $d->getKey(), (string) $data['name'], (string) $data['email'], (string) request()->route('subdomain', tenant()?->domains()->value('domain')));
                $result['emailed']
                    ? Notice::success(__('Invitation emailed to :email.', ['email' => $result['user']->email]))->send()
                    : Notice::warning(__('Your email isn\'t set up, so nothing was sent.'))->persistent()
                        ->body(__('Send :name this link (it works once, for 7 days): :link', ['name' => $result['user']->name, 'link' => $result['link']]))->send();

                return null;
            },
            '',
            form: [
                Input::text('name', __('Name'))->required()->maxLength(140),
                Input::email('email', __('Email'))->required()->maxLength(190)->help(__('They sign in to the customer portal with it and see this customer\'s invoices.')),
            ],
        )];
    }

    /** The questions of "Adjust Balance", with what the customer owes now. */
    private function adjustmentForm(Document $customer): array
    {
        $figures = HomeFigures::forCurrentUser();
        $company = $figures?->company();
        if (! $company) {
            return [];
        }
        $balance = CustomerAdjustmentController::balance($company->id, (int) $customer->getKey());
        $now = ['amount' => $figures->money(ltrim($balance, '-')), 'company' => $company->name];
        $labels = fn (array $values) => array_combine($values, array_map(fn ($v) => __($v), $values));
        $accounts = Account::query()->where(['company_id' => $company->id, 'is_group' => false, 'is_enabled' => true])->whereIn('root_type', ['Income', 'Expense', 'Equity'])
            ->orderBy('account_number')->get()->mapWithKeys(fn (Account $a) => [$a->id => $a->label()])->all();

        return [
            Input::select('direction', __('Change'), $labels(CustomerAdjustmentController::DIRECTIONS))->required()->help(match (bccomp($balance, '0', 3)) {
                1 => __('Now they owe :company :amount.', $now),
                -1 => __('Now :company owes them :amount.', $now),
                default => __('Now nothing is owed either way (:company).', $now),
            }),
            Input::number('amount', __('Amount'))->required()->min(0.001)->help(__('How much to add or take off, not the new balance. For money they paid, make a Payment instead.')),
            Input::select('reason', __('Reason'), $labels(CustomerAdjustmentController::REASONS))->required(),
            Input::select('account_id', __('Account'), $accounts)->searchable()->help(__('Where the other side goes. Empty: the one last used for this reason.')),
            Input::date('posting_date', __('Date'))->required()->default(now()->toDateString()),
            Input::textarea('remarks', __('Remark'), 2)->help(__('Shown on the customer\'s statement. Required for Correction and Other.')),
        ];
    }

    /** "Adjust Balance": the Customer Adjustment made and submitted in one step; the user stays on the customer. */
    private function adjustBalance(Document $customer, User $user, array $data): string
    {
        $asked = ['direction', 'amount', 'reason', 'account_id', 'posting_date', 'remarks'];
        $documents = app(DocumentService::class);
        try {
            $adjustment = DB::transaction(fn () => $documents->submit($documents->create(DocType::named('customer_adjustment'), [
                'customer_id' => $customer->getKey(), 'company_id' => (new HomeFigures($user))->company()?->id,
            ] + array_filter(array_intersect_key($data, array_flip($asked)), fn ($v) => filled($v)), $user)->refresh(), $user));
        } catch (ValidationException $e) {
            // Its own questions' messages go under them in the dialog.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $key) => [(in_array($key, $asked, true) ? 'data.' : '').$key => $m])->all());
        }

        return DocumentUrls::edit('customer_adjustment', $adjustment->getKey());
    }
}

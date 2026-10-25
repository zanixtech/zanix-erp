<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Portal\PortalInvites;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Customers (spec §6.3), with a credit limit per company: a number, or unlimited. */
class CustomerController extends DocumentController
{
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
            if (is_numeric($row['credit_limit'] ?? null) && bccomp((string) $row['credit_limit'], '0', 3) < 0) {
                $errors["credit_limits.{$i}.credit_limit"] = __('Row :n: a credit limit can\'t be negative (leave it empty for unlimited).', ['n' => $i + 1]);
            }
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

    public function actions(): array
    {
        return [new DocumentAction('inviteToPortal', __('Invite to portal'), 'heroicon-o-user-plus',
            fn (Document $d, User $u) => (bool) $d->is_enabled && app(Permissions::class)->can($u, DocType::named('customer'), PermissionType::Write),
            function (Document $d, User $u, array $data) {
                $result = app(PortalInvites::class)->invite((int) $d->getKey(), (string) $data['name'], (string) $data['email'], (string) request()->route('subdomain', tenant()?->domains()->value('domain')));
                $result['emailed']
                    ? Notification::make()->success()->title(__('Invitation emailed to :email.', ['email' => $result['user']->email]))->send()
                    : Notification::make()->warning()->persistent()->title(__('Your email isn\'t set up, so nothing was sent.'))
                        ->body(__('Send :name this link (it works once, for 7 days): :link', ['name' => $result['user']->name, 'link' => $result['link']]))->send();

                return null;
            },
            '',
            form: [
                TextInput::make('name')->label(__('Name'))->required()->maxLength(140),
                TextInput::make('email')->label(__('Email'))->required()->email()->maxLength(190)->helperText(__('They sign in to the customer portal with it and see this customer\'s invoices.')),
            ],
        )];
    }
}

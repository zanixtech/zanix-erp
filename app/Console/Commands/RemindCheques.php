<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\DocType;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ChequesDue;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('zanix:accounting:remind-cheques {--days=3 : Remind this many days before the cheque date} {--tenant=* : Only these tenant IDs}')]
#[Description('Remind the people who handle payments of cheques in hand that are due soon (once per cheque)')]
class RemindCheques extends Command
{
    public function handle(Permissions $permissions): int
    {
        $until = now()->addDays((int) $this->option('days'))->toDateString();

        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(function () use ($permissions, $until) {
                $cheques = DB::table('cheques')->where('status', 'In Hand')->whereNull('reminded_at')->where('cheque_date', '<=', $until)
                    ->leftJoin('customers', 'customers.id', '=', 'cheques.customer_id')->leftJoin('suppliers', 'suppliers.id', '=', 'cheques.supplier_id')
                    ->orderBy('cheque_date')->get(['cheques.*', 'customers.customer_name', 'suppliers.supplier_name']);
                if ($cheques->isEmpty()) {
                    return;
                }

                $docType = DocType::named('payment_entry');
                $companies = DocType::named('company');
                $handlers = User::query()->where('is_active', true)->get()->filter(fn (User $user) => $permissions->can($user, $docType, PermissionType::Submit));

                foreach ($cheques->groupBy('company_id') as $companyId => $group) {
                    $company = Company::query()->with('defaultCurrency')->find($companyId);
                    $lines = $group->map(fn ($c) => __(':direction :no :party: :amount on :date', [
                        'direction' => $c->direction === 'Received' ? __('Received') : __('Issued'), 'no' => $c->cheque_no,
                        'party' => $c->direction === 'Received' ? __('from :name', ['name' => $c->customer_name]) : __('to :name', ['name' => $c->supplier_name]),
                        'amount' => Money::format((string) $c->amount, (int) ($company?->defaultCurrency?->fraction_digits ?? 0)), 'date' => $c->cheque_date,
                    ]))->values()->all();
                    $handlers->filter(fn (User $user) => $permissions->canSee($user, $companies, (int) $companyId))
                        ->each(fn (User $user) => $user->notify(new ChequesDue((string) $company?->name, $lines)));
                    DB::table('cheques')->whereIn('id', $group->pluck('id'))->update(['reminded_at' => now()]);
                }
            }));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Mail\NoticeMail;
use App\Messaging\EmailNotConfigured;
use App\Messaging\TenantMailer;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\InstalmentsDue;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Money;
use App\Updates\Releases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('zanix:selling:remind-instalments {--days=3 : Remind this many days before the due date} {--tenant=* : Only these tenant IDs}')]
#[Description('Remind staff (and customers by email) of instalments due soon (once per instalment)')]
class RemindInstalments extends Command
{
    public function handle(Permissions $permissions, TenantMailer $mailer): int
    {
        $until = now()->addDays((int) $this->option('days'))->toDateString();

        app(Releases::class)->tenantsHere($this->option('tenant') ?: null)
            ->each(fn (Tenant $tenant) => $tenant->run(function () use ($permissions, $mailer, $until) {
                $due = DB::table('payment_schedules as s')->join('sales_invoices as i', fn ($j) => $j->on('i.id', '=', 's.parent_id')->where('s.parent_type', 'sales_invoice'))
                    ->join('customers as c', 'c.id', '=', 'i.customer_id')
                    ->where('i.docstatus', 1)
                    // Monthly instalments, and payments planned one by one.
                    ->where(fn ($q) => $q->where('i.instalment_count', '>', 0)
                        ->orWhereExists(fn ($p) => $p->from('planned_payments as p')->whereColumn('p.parent_id', 'i.id')->where('p.parent_type', 'sales_invoice')))
                    ->where('s.outstanding', '>', 0)->whereNull('s.reminded_at')
                    ->whereBetween('s.due_date', [now()->toDateString(), $until])->orderBy('s.due_date')
                    ->get(['s.id', 's.due_date', 's.outstanding', 'i.name as invoice', 'i.company_id', 'i.currency_id', 'i.remind_customer', 'c.customer_name', 'c.phone', 'c.email']);
                if ($due->isEmpty()) {
                    return;
                }

                $payments = DocType::named('payment_entry');
                $companies = DocType::named('company');
                $staff = User::query()->where('is_active', true)->get()->filter(fn (User $user) => $permissions->can($user, $payments, PermissionType::Submit));

                foreach ($due->groupBy('company_id') as $companyId => $group) {
                    $company = Company::query()->find($companyId);
                    $money = fn ($row) => Money::format((string) $row->outstanding, (int) (DB::table('currencies')->where('id', $row->currency_id)->value('fraction_digits') ?? 0))
                        .' '.DB::table('currencies')->where('id', $row->currency_id)->value('code');
                    $lines = $group->map(fn ($r) => __(':customer:phone: :amount on :date, :invoice', [
                        'customer' => $r->customer_name, 'phone' => $r->phone ? ' ('.$r->phone.')' : '', 'amount' => $money($r), 'date' => $r->due_date, 'invoice' => $r->invoice,
                    ]))->values()->all();
                    $staff->filter(fn (User $user) => $permissions->canSee($user, $companies, (int) $companyId))
                        ->each(fn (User $user) => $user->notify(new InstalmentsDue((string) $company?->name, $lines)));

                    foreach ($group->filter(fn ($r) => $r->remind_customer && filled($r->email)) as $row) {
                        try {
                            $mailer->send((new NoticeMail(
                                __('Instalment due on :date', ['date' => $row->due_date]),
                                __("Dear :customer,\n\nThis is a reminder that an instalment of :amount for invoice :invoice is due on :date.\n\nThank you,\n:company", [
                                    'customer' => $row->customer_name, 'amount' => $money($row), 'invoice' => $row->invoice, 'date' => $row->due_date, 'company' => $company?->name,
                                ]),
                            ))->to($row->email));
                        } catch (EmailNotConfigured) {
                            break; // the company sends no email: staff were reminded
                        } catch (Throwable $e) {
                            Log::warning('Instalment reminder email failed', ['invoice' => $row->invoice, 'error' => $e->getMessage()]);
                        }
                    }
                    DB::table('payment_schedules')->whereIn('id', $group->pluck('id'))->update(['reminded_at' => now()]);
                }
            }));

        return self::SUCCESS;
    }
}

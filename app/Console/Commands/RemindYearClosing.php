<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\DocType;
use App\Models\FiscalYear;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\YearClosingDue;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('zanix:accounting:remind-closing {--tenant=* : Only these tenant IDs}')]
#[Description('Remind the people who can close fiscal years when a year has ended and is still open (once per year)')]
class RemindYearClosing extends Command
{
    public function handle(Permissions $permissions): int
    {
        Tenant::query()->when($this->option('tenant'), fn ($q, $ids) => $q->whereIn('id', $ids))->lazyById()
            ->each(fn (Tenant $tenant) => $tenant->run(function () use ($permissions) {
                $years = FiscalYear::query()->where('is_closed', false)->whereNull('closing_reminded_at')
                    ->where('year_end_date', '<', now()->toDateString())->get();
                if ($years->isEmpty() || ! ($docType = DocType::query()->where('name', 'year_closing')->first())) {
                    return;
                }

                $companies = DocType::named('company');
                $closers = User::query()->where('is_active', true)->get()
                    ->filter(fn (User $user) => $permissions->can($user, $docType, PermissionType::Submit));

                foreach ($years as $year) {
                    $company = Company::query()->whereKey($year->company_id)->value('name');
                    $closers->filter(fn (User $user) => $permissions->canSee($user, $companies, $year->company_id))
                        ->each(fn (User $user) => $user->notify(new YearClosingDue($year, $company)));
                    $year->forceFill(['closing_reminded_at' => now()])->save();
                }
            }));

        return self::SUCCESS;
    }
}

<?php

namespace App\Filament\Owner\Resources\Customers\Pages;

use App\Billing\PlanChanges;
use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Customers\CustomerResource;
use App\Http\Controllers\WebsiteController;
use App\Models\Plan;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Section;
use Illuminate\Validation\ValidationException;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    /** A new customer made by the Zanix team (spec §8.2): their ERP is ready at once, on a 14-day trial. */
    protected function getHeaderActions(): array
    {
        return [Action::make('newCustomer')->label(__('New customer'))->icon('heroicon-o-plus')
            ->visible(fn () => OwnerRole::current()?->managesCustomers())
            ->schema([
                Section::make()->columns(2)->schema([
                    TextInput::make('company')->label(__('Company name'))->required()->maxLength(140),
                    TextInput::make('subdomain')->label(__('Address'))->required()->maxLength(63)->suffix('.'.config('zanix.domain'))
                        ->helperText(__('Lowercase letters, digits and dashes.')),
                    TextInput::make('admin_name')->label(__('Administrator\'s name'))->required()->maxLength(140),
                    TextInput::make('admin_email')->label(__('Administrator\'s email'))->required()->email(),
                    TextInput::make('admin_password')->label(__('First password'))->required()->password()->revealable()->minLength(10)
                        ->helperText(__('Give it to the administrator; they change it after signing in.')),
                    Select::make('currency')->label(__('Main currency'))->required()->default('IQD')->options(['IQD' => 'IQD', 'USD' => 'USD']),
                    Select::make('chart')->label(__('Chart of accounts'))->required()->default(config('zanix.default_chart'))
                        ->options(collect(WebsiteController::charts())->map(fn ($c) => $c['name'])->all()),
                    Select::make('locale')->label(__('Language'))->required()->default('ckb')->options(['ckb' => 'کوردی', 'ar' => 'العربية', 'en' => 'English']),
                    Select::make('plan_id')->label(__('Plan'))->options(fn () => Plan::query()->where('is_active', true)->orderBy('sort')->pluck('name', 'id')->all())
                        ->helperText(__('Empty: no limits.')),
                    Radio::make('billing_cycle')->label(__('Billed'))->inline()->default('monthly')->options(['monthly' => __('Monthly'), 'yearly' => __('Yearly')]),
                ]),
            ])
            ->action(function (array $data, Action $action) {
                try {
                    $tenant = app(TenantProvisioner::class)->provision(new NewTenant(
                        subdomain: strtolower(trim($data['subdomain'])), companyName: trim($data['company']), adminName: trim($data['admin_name']),
                        adminEmail: strtolower(trim($data['admin_email'])), adminPassword: $data['admin_password'], currency: $data['currency'], locale: $data['locale'], chart: $data['chart'] ?? null,
                    ));
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                    $action->halt();
                }
                if (filled($data['plan_id'] ?? null)) {
                    app(PlanChanges::class)->change($tenant, Plan::query()->findOrFail($data['plan_id']), $data['billing_cycle'] ?? 'monthly');
                }
                Notification::make()->success()->title(__(':customer is ready at :url (trial until :date).', ['customer' => $tenant->name, 'url' => $tenant->url(), 'date' => $tenant->trial_ends_at->toDateString()]))->persistent()->send();
            })];
    }
}

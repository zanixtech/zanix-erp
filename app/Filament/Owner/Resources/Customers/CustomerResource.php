<?php

namespace App\Filament\Owner\Resources\Customers;

use App\Billing\PlanChanges;
use App\Filament\Owner\Resources\Customers\Pages\ListCustomers;
use App\Models\Plan;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Zanix customers (spec §8.2); part 1: their plan. Suspend, delete and the dashboard follow. */
class CustomerResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static ?string $slug = 'customers';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('customer');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Customers');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['domains', 'plan', 'pendingPlan']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Customer'))->searchable()->sortable(),
                TextColumn::make('subdomain')->label(__('Address'))->state(fn (Tenant $r) => $r->subdomain()),
                TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(str($state->value)->headline()->toString())),
                TextColumn::make('plan.name')->label(__('Plan'))->placeholder(__('No plan (no limits)'))
                    ->description(fn (Tenant $r) => $r->pendingPlan ? __('Changing to :plan: waiting for the customer to choose users', ['plan' => $r->pendingPlan->name]) : null),
                TextColumn::make('billing_cycle')->label(__('Billed'))->formatStateUsing(fn ($state) => $state === 'yearly' ? __('Yearly') : __('Monthly')),
                TextColumn::make('created_at')->label(__('Since'))->date()->sortable(),
            ])
            ->recordActions([
                Action::make('changePlan')->label(__('Change plan'))->icon('heroicon-o-arrows-right-left')
                    ->fillForm(fn (Tenant $r) => ['plan_id' => $r->plan_id, 'billing_cycle' => $r->billing_cycle])
                    ->schema([
                        Select::make('plan_id')->label(__('Plan'))->required()->options(fn () => Plan::query()->where('is_active', true)->orderBy('sort')->pluck('name', 'id')->all()),
                        Radio::make('billing_cycle')->label(__('Billed'))->required()->inline()->options(['monthly' => __('Monthly'), 'yearly' => __('Yearly')]),
                    ])
                    ->action(function (Tenant $record, array $data) {
                        $plan = Plan::query()->findOrFail($data['plan_id']);
                        app(PlanChanges::class)->change($record, $plan, $data['billing_cycle']) === 'applied'
                            ? Notification::make()->success()->title(__(':customer is now on :plan.', ['customer' => $record->name, 'plan' => $plan->name]))->send()
                            : Notification::make()->warning()->title(__(':customer has more users than :plan allows. Their administrator is asked to choose who keeps access; the plan changes then.', ['customer' => $record->name, 'plan' => $plan->name]))->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomers::route('/')];
    }
}

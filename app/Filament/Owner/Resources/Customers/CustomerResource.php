<?php

namespace App\Filament\Owner\Resources\Customers;

use App\Billing\Lifecycle;
use App\Billing\PlanChanges;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Customers\Pages\ListCustomers;
use App\Models\Plan;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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
                TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn ($state) => __(str($state->value)->headline()->toString()))
                    ->color(fn ($state) => match ($state) {
                        TenantStatus::Active => 'success', TenantStatus::Trial => 'info', TenantStatus::ReadOnly => 'warning', default => 'danger'
                    })
                    ->description(fn (Tenant $r) => match ($r->status) {
                        TenantStatus::Trial => __('Trial until :date', ['date' => $r->trial_ends_at?->toDateString()]),
                        TenantStatus::Active => __('Paid until :date', ['date' => $r->paid_until?->toDateString()]),
                        TenantStatus::Cancelled => __('Deleted on :date', ['date' => $r->delete_after?->toDateString()]),
                        default => $r->status_reason,
                    }),
                TextColumn::make('plan.name')->label(__('Plan'))->placeholder(__('No plan (no limits)'))
                    ->description(fn (Tenant $r) => $r->pendingPlan ? __('Changing to :plan: waiting for the customer to choose users', ['plan' => $r->pendingPlan->name]) : null),
                TextColumn::make('billing_cycle')->label(__('Billed'))->formatStateUsing(fn ($state) => $state === 'yearly' ? __('Yearly') : __('Monthly')),
                TextColumn::make('created_at')->label(__('Since'))->date()->sortable(),
            ])
            ->recordActions([ActionGroup::make([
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
                ...self::lifecycleActions(),
            ])]);
    }

    /** Trial, paid until, suspend, cancel and delete (spec §8.1–8.3). */
    private static function lifecycleActions(): array
    {
        $done = fn (string $text) => Notification::make()->success()->title($text)->send();
        $lifecycle = fn () => app(Lifecycle::class);

        return [
            Action::make('extendTrial')->label(__('Extend trial'))->icon('heroicon-o-clock')
                ->visible(fn (Tenant $r) => $r->status === TenantStatus::Trial || ($r->status === TenantStatus::ReadOnly && ! $r->paid_until))
                ->schema([TextInput::make('days')->label(__('Days'))->required()->integer()->minValue(1)->maxValue(90)->default(7)])
                ->action(fn (Tenant $r, array $data) => $lifecycle()->extendTrial($r, (int) $data['days']) ?? $done(__('Trial extended to :date.', ['date' => $r->refresh()->trial_ends_at->toDateString()]))),
            Action::make('paidUntil')->label(__('Paid until'))->icon('heroicon-o-banknotes')
                ->visible(fn (Tenant $r) => ! in_array($r->status, [TenantStatus::Suspended, TenantStatus::Cancelled], true))
                ->fillForm(fn (Tenant $r) => ['paid_until' => $r->paid_until?->toDateString()])
                ->schema([DatePicker::make('paid_until')->label(__('Paid until'))->required()->helperText(__('Until payments are recorded in the portal, set the end of the paid period here. One day of grace follows, then read-only.'))])
                ->action(fn (Tenant $r, array $data) => $lifecycle()->paidUntil($r, $data['paid_until']) ?? $done(__(':customer is :status.', ['customer' => $r->name, 'status' => __(str($r->refresh()->status->value)->headline()->toString())]))),
            Action::make('suspend')->label(__('Suspend'))->icon('heroicon-o-pause-circle')->color('warning')
                ->visible(fn (Tenant $r) => ! in_array($r->status, [TenantStatus::Suspended, TenantStatus::Cancelled], true))
                ->schema([Textarea::make('reason')->label(__('Why (shown to the customer)'))->required()->maxLength(255)])
                ->action(fn (Tenant $r, array $data) => $lifecycle()->suspend($r, $data['reason']) ?? $done(__(':customer is suspended; it can be resumed.', ['customer' => $r->name]))),
            Action::make('resume')->label(__('Resume'))->icon('heroicon-o-play-circle')
                ->visible(fn (Tenant $r) => $r->status === TenantStatus::Suspended)->requiresConfirmation()
                ->action(fn (Tenant $r) => $lifecycle()->resume($r) ?? $done(__(':customer is back.', ['customer' => $r->name]))),
            Action::make('cancel')->label(__('Cancel subscription'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (Tenant $r) => $r->status !== TenantStatus::Cancelled)->requiresConfirmation()
                ->modalDescription(__('The customer can still sign in, see and export everything for 30 days; then the data is deleted (a final backup is kept 90 days).'))
                ->action(fn (Tenant $r) => $lifecycle()->cancel($r) ?? $done(__(':customer is cancelled; the data is deleted on :date.', ['customer' => $r->name, 'date' => $r->refresh()->delete_after->toDateString()]))),
            Action::make('undoCancel')->label(__('Undo cancel'))->icon('heroicon-o-arrow-uturn-left')
                ->visible(fn (Tenant $r) => $r->status === TenantStatus::Cancelled)->requiresConfirmation()
                ->action(fn (Tenant $r) => $lifecycle()->undoCancel($r) ?? $done(__(':customer is no longer cancelled.', ['customer' => $r->name]))),
            Action::make('delete')->label(__('Delete now'))->icon('heroicon-o-trash')->color('danger')
                ->modalDescription(fn (Tenant $r) => __('Everything of :customer is deleted now. A final backup is kept 90 days. Type the customer\'s name to confirm.', ['customer' => $r->name]))
                ->schema(fn (Tenant $r) => [TextInput::make('confirm')->label(__('Customer name'))->required()->in([$r->name])->validationMessages(['in' => __('Type the name exactly: :name', ['name' => $r->name])])])
                ->action(function (Tenant $r) use ($done) {
                    $backup = app(Lifecycle::class)->delete($r, auth('owner')->user()?->name);
                    $done(__(':customer was deleted. Final backup: :file.', ['customer' => $backup->tenant_name, 'file' => basename($backup->path)]));
                }),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomers::route('/')];
    }
}

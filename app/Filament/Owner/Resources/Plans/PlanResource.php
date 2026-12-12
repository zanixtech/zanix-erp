<?php

namespace App\Filament\Owner\Resources\Plans;

use App\Enums\OwnerRole;
use App\Filament\Owner\Resources\Plans\Pages\CreatePlan;
use App\Filament\Owner\Resources\Plans\Pages\EditPlan;
use App\Filament\Owner\Resources\Plans\Pages\ListPlans;
use App\Filament\ResourceMovedToReact;
use App\Models\Plan;
use App\Models\Tenant;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Plans and their prices and limits (spec §8.1), changed from the owner portal at any time. Moved to React (/next/owner/plans). */
class PlanResource extends Resource
{
    use ResourceMovedToReact;

    protected static ?string $model = Plan::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 2;

    protected static function reactPath(): string
    {
        return config('zanix.owner_path').'/plans';
    }

    public static function canAccess(): bool
    {
        return (bool) OwnerRole::current()?->seesMoney();
    }

    public static function getModelLabel(): string
    {
        return __('plan');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Plans');
    }

    public static function form(Schema $schema): Schema
    {
        $limit = fn (string $name, string $label, string $help) => TextInput::make($name)->label($label)->integer()->minValue(1)->helperText($help);

        return $schema->columns(1)->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('Plan name'))->required()->maxLength(100)->unique(ignoreRecord: true)->placeholder(__('For example Starter, Business, Enterprise')),
                TextInput::make('sort')->label(__('Order on the website'))->integer()->default(0),
                Textarea::make('description')->label(__('Description'))->rows(2)->maxLength(500)->columnSpanFull(),
            ]),
            Section::make(__('Price (USD)'))->columns(2)->schema([
                TextInput::make('monthly_price')->label(__('Per month'))->required()->numeric()->minValue(0)->prefix('$'),
                TextInput::make('yearly_price')->label(__('Per year'))->required()->numeric()->minValue(0)->prefix('$'),
            ]),
            Section::make(__('Limits'))->columns(3)->schema([
                $limit('max_users', __('Active users'), __('Empty: unlimited.')),
                $limit('max_companies', __('Companies'), __('Empty: unlimited.')),
                TextInput::make('storage_mb')->label(__('Storage (MB)'))->required()->integer()->minValue(1)->default(1024)->helperText(__('For attachments. 1024 MB = 1 GB.')),
                CheckboxList::make('modules')->label(__('Modules'))->columnSpanFull()->columns(5)
                    ->options(collect(Plan::OPTIONAL_MODULES)->map(fn ($l) => __($l))->all())->default(array_keys(Plan::OPTIONAL_MODULES))
                    ->helperText(__('Setup and Accounting are always included.')),
            ]),
            Section::make()->columns(2)->schema([
                Toggle::make('is_public')->label(__('Shown on the website'))->default(true),
                Toggle::make('is_active')->label(__('Can be chosen'))->default(true)->helperText(__('Off: customers already on it keep it; no one new can choose it.')),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('name')->label(__('Plan'))->searchable()->sortable(),
                TextColumn::make('monthly_price')->label(__('Per month'))->money('USD'),
                TextColumn::make('yearly_price')->label(__('Per year'))->money('USD'),
                TextColumn::make('max_users')->label(__('Users'))->placeholder(__('Unlimited')),
                TextColumn::make('max_companies')->label(__('Companies'))->placeholder(__('Unlimited')),
                TextColumn::make('storage_mb')->label(__('Storage'))->formatStateUsing(fn (int $state) => $state >= 1024 ? round($state / 1024, 1).' GB' : $state.' MB'),
                TextColumn::make('modules')->label(__('Modules'))->badge()->formatStateUsing(fn ($state) => __(Plan::OPTIONAL_MODULES[$state] ?? $state)),
                TextColumn::make('customers')->label(__('Customers'))->state(fn (Plan $r) => Tenant::query()->where('plan_id', $r->id)->count()),
                IconColumn::make('is_active')->label(__('Active'))->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPlans::route('/'), 'create' => CreatePlan::route('/create'), 'edit' => EditPlan::route('/{record}/edit')];
    }
}

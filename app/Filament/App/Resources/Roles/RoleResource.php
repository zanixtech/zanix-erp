<?php

namespace App\Filament\App\Resources\Roles;

use App\Filament\App\Resources\AdminOnly;
use App\Filament\App\Resources\Roles\Pages\CreateRole;
use App\Filament\App\Resources\Roles\Pages\EditRole;
use App\Filament\App\Resources\Roles\Pages\ListRoles;
use App\Models\DocType;
use App\Models\Role;
use App\Permissions\PermissionType;
use App\Permissions\RoleManager;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Roles and what they may do with each document type (spec §4.11). */
class RoleResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = Role::class;

    protected static ?string $slug = 'settings/roles';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('role');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Roles');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label(__('Role name'))->required()->maxLength(100)
                    ->placeholder(__('For example: Cashier, Accountant, Storekeeper')),
                Textarea::make('description')->label(__('Description'))->rows(2),
            ]),
            Section::make(__('Selling controls'))->columns(2)->schema([
                TextInput::make('max_discount')->label(__('Maximum discount (%)'))->numeric()->minValue(0)->maxValue(100)
                    ->helperText(__('Bigger discounts need a manager\'s approval PIN. Empty: no limit.')),
                Toggle::make('can_approve')->label(__('Approves discounts, credit limits and refunds'))
                    ->helperText(__('Users with this role approve with their approval PIN (set under "Approval PIN").')),
            ]),
            ...self::permissionSections(),
        ]);
    }

    /** One section per module; one row of checkboxes per document type. */
    private static function permissionSections(): array
    {
        return DocType::query()->where('is_child', false)->orderBy('module')->orderBy('id')->get()
            ->groupBy('module')
            ->map(fn ($docTypes, $module) => Section::make((string) str($module)->headline())
                ->description(__('Ticking anything also lets the role see those records.'))
                ->collapsible()
                ->schema($docTypes->map(fn (DocType $docType) => CheckboxList::make("permissions.{$docType->id}")
                    ->label($docType->displayLabel())
                    ->options(collect(PermissionType::for($docType))->mapWithKeys(fn (PermissionType $p) => [$p->value => $p->label()])->all())
                    ->columns(['default' => 2, 'md' => 4, 'xl' => 7])
                    ->bulkToggleable())->all()))
            ->values()->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('users'))
            ->columns([
                TextColumn::make('name')->label(__('Role name'))->searchable()->sortable(),
                TextColumn::make('description')->label(__('Description'))->limit(80),
                TextColumn::make('users_count')->label(__('Users'))->numeric(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('delete')->label(__('Delete'))->icon('heroicon-o-trash')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Role $record) => trans_choice('{0} No users have this role.|{1} 1 user loses the permissions of this role.|[2,*] :count users lose the permissions of this role.', $record->users_count, ['count' => $record->users_count]))
                    ->action(fn (Role $record) => app(RoleManager::class)->delete($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}

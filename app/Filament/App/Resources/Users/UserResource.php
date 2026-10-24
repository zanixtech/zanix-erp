<?php

namespace App\Filament\App\Resources\Users;

use App\Filament\App\Resources\AdminOnly;
use App\Filament\App\Resources\Users\Pages\CreateUser;
use App\Filament\App\Resources\Users\Pages\EditUser;
use App\Filament\App\Resources\Users\Pages\ListUsers;
use App\Metadata\LinkOptions;
use App\Models\Company;
use App\Models\DocType;
use App\Models\Language;
use App\Models\Role;
use App\Models\User;
use App\Permissions\Permissions;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

/** Users of this company system, their roles and restrictions (spec §4.11). */
class UserResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = User::class;

    protected static ?string $slug = 'settings/users';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('user');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users');
    }

    /** @return array<string, string> enabled languages, by their own name (spec §4.3) */
    public static function languages(): array
    {
        return Language::enabled()->pluck('native_name', 'code')->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('Account'))->columns(2)->schema([
                TextInput::make('name')->label(__('Full name'))->required()->maxLength(140),
                TextInput::make('email')->label(__('Email'))->email()->required()->maxLength(190)
                    ->helperText(__('People sign in with their email.')),
                Select::make('locale')->label(__('Language'))->options(self::languages())->default('en')->selectablePlaceholder(false),
                Select::make('default_company_id')->label(__('Default company'))
                    ->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')),
                TextInput::make('password')->label(fn (string $operation) => $operation === 'create' ? __('Password') : __('Set a new password'))
                    ->password()->revealable()->required(fn (string $operation) => $operation === 'create')
                    ->helperText(fn (string $operation) => $operation === 'edit' ? __('Leave empty to keep the current password.') : __('At least 10 characters.')),
                Grid::make(1)->schema([
                    Toggle::make('is_active')->label(__('Can sign in'))->default(true),
                    Toggle::make('is_admin')->label(__('Administrator'))
                        ->helperText(__('Full access to everything, including users, roles and settings.')),
                ]),
            ]),
            Section::make(__('Roles'))
                ->description(__('What this user may do. Administrators don\'t need roles.'))
                ->schema([
                    CheckboxList::make('roles')->hiddenLabel()->columns(3)
                        ->options(fn () => Role::query()->orderBy('name')->pluck('name', 'id'))
                        ->noSearchResultsMessage(__('No roles yet. Create roles first.')),
                ]),
            Section::make(__('Restrictions'))
                ->description(__('Limit which records this user sees. Leave empty for no limit.'))
                ->columns(2)
                ->schema(fn () => self::restrictionFields()),
        ]);
    }

    /** @return list<Select> */
    public static function restrictionFields(): array
    {
        return DocType::query()->whereIn('name', Permissions::RESTRICTABLE)->get()
            ->map(fn (DocType $docType) => Select::make("restrictions.{$docType->name}")
                ->label(__('Only these :doctype records', ['doctype' => $docType->displayLabel()]))
                ->multiple()->searchable()
                ->options(fn () => app(LinkOptions::class)->search($docType->name, null))
                ->getSearchResultsUsing(fn (?string $search) => app(LinkOptions::class)->search($docType->name, $search))
                ->getOptionLabelsUsing(fn (array $values) => collect($values)->mapWithKeys(fn ($id) => [$id => app(LinkOptions::class)->label($docType->name, $id)])->all()))
            ->values()->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('roles'))
            ->columns([
                TextColumn::make('name')->label(__('Full name'))->searchable()->sortable(),
                TextColumn::make('email')->label(__('Email'))->searchable()->sortable(),
                TextColumn::make('roles.name')->label(__('Roles'))->badge()->color('gray'),
                IconColumn::make('is_admin')->label(__('Administrator'))->boolean(),
                IconColumn::make('is_active')->label(__('Can sign in'))->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('Can sign in')),
                TernaryFilter::make('is_admin')->label(__('Administrator')),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}

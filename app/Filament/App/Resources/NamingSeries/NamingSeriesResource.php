<?php

namespace App\Filament\App\Resources\NamingSeries;

use App\Filament\App\Resources\NamingSeries\Pages\ManageNamingSeries;
use App\Metadata\NamingRule;
use App\Metadata\NamingSeriesGenerator;
use App\Models\Company;
use App\Models\DocType;
use App\Models\NamingSeries;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Settings → Naming series: document numbering per company (spec §4.2). */
class NamingSeriesResource extends Resource
{
    protected static ?string $model = NamingSeries::class;

    protected static ?string $slug = 'settings/naming-series';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hashtag';

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getModelLabel(): string
    {
        return __('naming series');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Naming series');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('doc_type_id')->label(__('Document type'))->required()
                ->options(fn () => DocType::query()->where('naming_rule', '!=', NamingRule::None)->get()
                    ->mapWithKeys(fn (DocType $d) => [$d->id => $d->displayLabel()])),
            Select::make('company_id')->label(__('Company'))
                ->placeholder(__('All companies'))
                ->options(fn () => Company::query()->orderBy('name')->pluck('name', 'id')),
            TextInput::make('pattern')->label(__('Pattern'))->required()->maxLength(140)->live(debounce: 400)
                ->helperText(fn (Get $get) => self::preview($get('pattern'), $get('company_id')))
                ->rules([fn () => function (string $attribute, mixed $value, Closure $fail) {
                    if ($error = app(NamingSeriesGenerator::class)->patternError((string) $value)) {
                        $fail($error);
                    }
                }]),
            Toggle::make('is_default')->label(__('Default for this company')),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['docType', 'company']))
            ->columns([
                TextColumn::make('docType.label')->label(__('Document type'))->formatStateUsing(fn ($state, NamingSeries $r) => $r->docType->displayLabel()),
                TextColumn::make('company.name')->label(__('Company'))->placeholder(__('All companies')),
                TextColumn::make('pattern')->label(__('Pattern'))->fontFamily('mono'),
                TextColumn::make('example')->label(__('Next number looks like'))
                    ->state(fn (NamingSeries $r) => self::example($r->pattern, $r->company)),
                IconColumn::make('is_default')->label(__('Default'))->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageNamingSeries::route('/')];
    }

    private static function preview(?string $pattern, mixed $companyId): string
    {
        $help = __('Parts are separated by dots: YYYY, YY, MM, DD, ABBR (company abbreviation) and #### (the counter).');

        if (blank($pattern) || app(NamingSeriesGenerator::class)->patternError($pattern)) {
            return $help;
        }

        return $help.' '.__('Example: :example', ['example' => self::example($pattern, $companyId ? Company::query()->find($companyId) : null)]);
    }

    private static function example(string $pattern, ?Company $company): string
    {
        try {
            [$prefix, $digits, $suffix] = app(NamingSeriesGenerator::class)->resolve($pattern, now(), $company);
        } catch (\InvalidArgumentException) {
            return '—';
        }

        return $prefix.str_pad('1', $digits, '0', STR_PAD_LEFT).$suffix;
    }
}

<?php

namespace App\Filament\App\Resources\PrintFormats;

use App\Filament\App\Resources\PrintFormats\Pages\CreatePrintFormat;
use App\Filament\App\Resources\PrintFormats\Pages\EditPrintFormat;
use App\Filament\App\Resources\PrintFormats\Pages\ListPrintFormats;
use App\Models\DocType;
use App\Models\PrintFormat;
use App\Printing\Exceptions\TemplateError;
use App\Printing\PrintRenderer;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language as CodeLanguage;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;

/** Settings → Print formats: a company's own print templates (spec §4.6). */
class PrintFormatResource extends Resource
{
    protected static ?string $model = PrintFormat::class;

    protected static ?string $slug = 'settings/print-formats';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-printer';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getModelLabel(): string
    {
        return __('print format');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Print formats');
    }

    public static function starterTemplate(): string
    {
        return (string) file_get_contents(resource_path('print/starter.twig'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(2)->schema([
                Select::make('doc_type_id')->label(__('Document type'))->required()
                    ->options(fn () => DocType::query()->where('is_child', false)->get()->mapWithKeys(fn (DocType $d) => [$d->id => $d->displayLabel()])),
                TextInput::make('name')->label(__('Name'))->required()->maxLength(100)
                    ->rule(fn ($get, ?PrintFormat $record) => Rule::unique('print_formats', 'name')->where('doc_type_id', $get('doc_type_id'))->ignore($record?->id))
                    ->validationMessages(['unique' => __('This document type already has a print format with this name. Choose another name.')]),
                Select::make('paper')->label(__('Paper'))->options(PrintFormat::PAPERS)->default('A4')->selectablePlaceholder(false),
                Select::make('orientation')->label(__('Orientation'))->options(['P' => __('Portrait'), 'L' => __('Landscape')])->default('P')->selectablePlaceholder(false),
                Toggle::make('is_default')->label(__('Use by default for this document type')),
            ]),
            Section::make(__('Template'))
                ->description(__('HTML with Twig: {{ doc.customer_name }}, {{ label(\'customer_name\') }}, {% for row in doc.items %} ... {% endfor %}. Customer templates run in a sandbox: only safe tags and filters work.'))
                ->schema([
                    CodeEditor::make('template')->hiddenLabel()->language(CodeLanguage::Html)->required()
                        ->default(fn () => self::starterTemplate())
                        ->rule(fn ($get) => function (string $attribute, mixed $value, Closure $fail) use ($get) {
                            try {
                                app(PrintRenderer::class)->validateTemplate((string) $value, (string) ($get('name') ?: __('new format')));
                            } catch (TemplateError $e) {
                                $fail($e->getMessage());
                            }
                        }),
                    Textarea::make('css')->label(__('Extra CSS'))->rows(4),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('docType'))
            ->columns([
                TextColumn::make('docType.name')->label(__('Document type'))->formatStateUsing(fn ($state, PrintFormat $r) => $r->docType->displayLabel()),
                TextColumn::make('name')->label(__('Name'))->searchable(),
                TextColumn::make('paper')->label(__('Paper')),
                IconColumn::make('is_default')->label(__('Default'))->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    /** Only one default per document type. */
    public static function keepOneDefault(PrintFormat $format): void
    {
        if ($format->is_default) {
            PrintFormat::query()->where('doc_type_id', $format->doc_type_id)->whereKeyNot($format->id)->update(['is_default' => false]);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPrintFormats::route('/'),
            'create' => CreatePrintFormat::route('/create'),
            'edit' => EditPrintFormat::route('/{record}/edit'),
        ];
    }
}

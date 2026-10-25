<?php

namespace App\Filament\App\Documents;

use App\Metadata\FieldType;
use App\Metadata\LinkOptions;
use App\Metadata\NamingRule;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Language;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Builds the Filament form of any doc type from its metadata (spec §4.2):
 * tab, section and column breaks become the layout, data fields become
 * inputs. Validation runs in DocumentService, so its messages are the same
 * for the UI, imports and the API; fields here only mark "required".
 */
class DocumentForm
{
    /**
     * @param  list<string>  $hiddenForUser  optional fields the user hid for themselves
     * @param  list<string>  $namingPatterns  numbering patterns the user can choose from (create only)
     * @return list<Component>
     */
    public static function components(DocType $docType, string $operation, array $hiddenForUser = [], array $namingPatterns = []): array
    {
        $tabs = [[null, [[null, [[]]]]]]; // [tabLabel, [[sectionLabel, [column, ...]]]]

        foreach ($docType->fields as $field) {
            if ($field->is_archived) {
                continue;
            }

            $tab = array_key_last($tabs);
            $section = array_key_last($tabs[$tab][1]);

            match ($field->fieldtype) {
                FieldType::TabBreak => $tabs[] = [$field->displayLabel(), [[null, [[]]]]],
                FieldType::SectionBreak => $tabs[$tab][1][] = [$field->displayLabel(), [[]]],
                FieldType::ColumnBreak => $tabs[$tab][1][$section][1][] = [],
                FieldType::Table => self::isVisible($field, $hiddenForUser)
                    ? $tabs[$tab][1][$section][1][array_key_last($tabs[$tab][1][$section][1])][] = self::table($docType, $field)
                    : null,
                default => self::isVisible($field, $hiddenForUser)
                    ? $tabs[$tab][1][$section][1][array_key_last($tabs[$tab][1][$section][1])][] = self::field($field)
                    : null,
            };
        }

        if ($identity = self::identityField($docType, $operation, $namingPatterns)) {
            array_unshift($tabs[0][1][0][1][0], $identity);
        }
        if ($docType->dataFields()->contains('is_translatable', true)) {
            // Values per language, edited with the translate button next to each translatable field.
            array_unshift($tabs[0][1][0][1][0], Hidden::make('_translations')->default([]));
        }

        $built = array_values(array_filter(array_map(
            fn (array $tab) => [$tab[0], self::sections($tab[1])],
            $tabs,
        ), fn (array $tab) => $tab[1] !== []));

        if (count($built) <= 1) {
            return $built[0][1] ?? [];
        }

        return [
            Tabs::make('tabs')
                ->tabs(array_map(fn (array $tab) => Tab::make($tab[0] ?? __('Details'))->schema($tab[1]), $built))
                ->persistTabInQueryString(),
        ];
    }

    /** One input for a data field. Also used for default values in "My form". */
    public static function field(DocField $field): Field
    {
        $name = $field->fieldname;

        $component = match ($field->fieldtype) {
            FieldType::Text => Textarea::make($name)->rows(3),
            FieldType::Int => TextInput::make($name)->inputMode('numeric'),
            FieldType::Float, FieldType::Currency => TextInput::make($name)->inputMode('decimal'),
            FieldType::Check => Toggle::make($name),
            FieldType::Date => DatePicker::make($name),
            FieldType::Datetime => DateTimePicker::make($name)->seconds(false),
            FieldType::Select => Select::make($name)->options(array_combine($field->selectOptions(), $field->selectOptions()) ?: []),
            FieldType::Link => self::link($field),
            FieldType::Email => TextInput::make($name)->email(),
            FieldType::Phone => TextInput::make($name)->tel(),
            FieldType::Password => TextInput::make($name)->password()->autocomplete('one-time-code'),
            default => TextInput::make($name),
        };

        if ($component instanceof TextInput && $length = $field->length ?? $field->fieldtype->defaultLength()) {
            $component->extraInputAttributes(['maxlength' => $length]);
        }
        if ($component instanceof TextInput && $field->is_translatable) {
            $component->suffixAction(self::translateAction($field));
        }

        return $component
            ->label($field->displayLabel())
            ->helperText($field->displayDescription())
            ->markAsRequired($field->is_required)
            ->disabled($field->is_read_only)
            ->dehydrated(! $field->is_read_only);
    }

    /** "Item Name in other languages": one input per enabled language (spec §4.3). */
    private static function translateAction(DocField $field): Action
    {
        $path = '_translations.'.$field->fieldname;

        return Action::make('translate_'.$field->fieldname)
            ->icon('heroicon-o-language')
            ->tooltip(__('In other languages'))
            ->modalHeading(__(':label in other languages', ['label' => $field->displayLabel()]))
            ->modalDescription(__('Prints and lists in a language use its value; empty ones use the main value.'))
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('Done'))
            ->fillForm(fn (Get $get) => (array) ($get($path) ?? []))
            ->schema(fn () => Language::enabled()->map(fn (Language $language) => TextInput::make($language->code)
                ->label($language->native_name)
                ->extraInputAttributes(['dir' => $language->direction]))->all())
            ->action(fn (array $data, Set $set) => $set($path, $data));
    }

    /** Child rows as an editable table; columns come from the child doc type. */
    private static function table(DocType $docType, DocField $field): Repeater
    {
        $child = $docType->childDocType($field);
        $columns = $child->dataFields()->reject(fn (DocField $f) => $f->is_hidden)->values();
        // Like ERPNext's grid: when the line type marks "in list view" fields, the table shows those
        // (other values, e.g. a computed rate, are filled in by the document's rules).
        if ($columns->contains('in_list_view', true)) {
            $columns = $columns->filter(fn (DocField $f) => $f->in_list_view || $f->is_required)->values();
        }

        return Repeater::make($field->fieldname)
            ->label($field->displayLabel())
            ->helperText($field->displayDescription())
            ->markAsRequired($field->is_required)
            ->table($columns->map(fn (DocField $f) => TableColumn::make($f->displayLabel())->markAsRequired($f->is_required)
                ->width(match ($f->fieldtype) {
                    FieldType::Link => '18rem',
                    FieldType::Currency, FieldType::Float, FieldType::Int => '10rem',
                    FieldType::Check => '5rem',
                    default => null,
                }))->all())
            ->schema([
                Hidden::make('id'),
                ...$columns->map(fn (DocField $f) => self::field($f)->hiddenLabel()->helperText(null))->all(),
            ])
            ->defaultItems(0)
            ->addActionLabel(__('Add row'))
            ->reorderable(! $field->is_read_only)
            // A read-only table is filled by the document's rules: shown when it has rows, never sent back.
            ->addable(! $field->is_read_only)->deletable(! $field->is_read_only)->dehydrated(! $field->is_read_only)
            ->visible(fn ($state) => ! $field->is_read_only || filled($state))
            ->columnSpanFull();
    }

    private static function link(DocField $field): Select
    {
        $target = $field->linkTarget();
        // "$company_id" in link filters: the document's value; in a line, the parent document's.
        $filters = fn (Get $get) => $field->resolvedLinkFilters(fn (string $name) => $get($name) ?? $get("../../{$name}"));

        return Select::make($field->fieldname)
            ->searchable()
            ->options(fn (Get $get) => app(LinkOptions::class)->search($target, null, $filters($get)))
            ->getSearchResultsUsing(fn (?string $search, Get $get) => app(LinkOptions::class)->search($target, $search, $filters($get)))
            ->getOptionLabelUsing(fn ($value) => app(LinkOptions::class)->label($target, $value));
    }

    /** Required fields are always shown; optional ones can be hidden globally or by the user. */
    private static function isVisible(DocField $field, array $hiddenForUser): bool
    {
        return $field->is_required || (! $field->is_hidden && ! in_array($field->fieldname, $hiddenForUser, true));
    }

    /** The document number / ID field, depending on the naming rule. */
    private static function identityField(DocType $docType, string $operation, array $namingPatterns): ?Field
    {
        return match (true) {
            $docType->naming_rule === NamingRule::ManualOrSeries => TextInput::make('name')
                ->label(__('ID'))
                ->disabled($operation === 'edit')
                ->dehydrated($operation === 'create')
                ->helperText($operation === 'create' && $namingPatterns ? __('Leave empty to number it automatically.') : null),
            $docType->naming_rule === NamingRule::Series && $operation === 'edit' => TextInput::make('name')
                ->label(__('Number'))->disabled()->dehydrated(false),
            $docType->naming_rule === NamingRule::Series && count($namingPatterns) > 1 => Select::make('naming_pattern')
                ->label(__('Numbering'))
                ->options(array_combine($namingPatterns, $namingPatterns))
                ->default($namingPatterns[0])
                ->selectablePlaceholder(false),
            default => null,
        };
    }

    /**
     * @param  list<array{0: ?string, 1: list<list<Field>>}>  $sections
     * @return list<Section>
     */
    private static function sections(array $sections): array
    {
        $built = [];

        foreach ($sections as [$label, $columns]) {
            $columns = array_values(array_filter($columns));
            if ($columns === []) {
                continue;
            }

            $built[] = Section::make($label)->schema([
                Grid::make(['default' => 1, 'md' => count($columns)])
                    ->schema(array_map(fn (array $fields) => Group::make($fields), $columns)),
            ]);
        }

        return $built;
    }
}

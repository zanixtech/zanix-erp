<?php

namespace App\Filament\App\Pages;

use App\Filament\App\Documents\DocumentForm;
use App\Filament\App\Pages\Documents\InteractsWithDocType;
use App\Filament\App\Pages\Documents\ListDocuments;
use App\Metadata\CustomFieldManager;
use App\Metadata\DefaultScope;
use App\Metadata\FieldDefaults;
use App\Metadata\FieldType;
use App\Models\Company;
use App\Models\DocField;
use App\Models\DocType;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Administrators change a form without code (spec §4.2): add custom fields,
 * rename, reorder, make optional fields required or hidden, set defaults for
 * the whole company. Like ERPNext's "Customize Form".
 */
class CustomizeForm extends Page implements HasTable
{
    use InteractsWithDocType;
    use InteractsWithTable;

    protected static ?string $slug = 'customize-form/{doctype}';

    protected static bool $shouldRegisterNavigation = false;

    public function mount(string $doctype): void
    {
        $this->doctype = $doctype;
        $this->docType();
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'customize-form';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Customize form: :doctype', ['doctype' => $this->docType()->displayLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [ListDocuments::getUrl(['doctype' => $this->doctype]) => $this->docType()->displayLabel(), __('Customize form')];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => DocField::query()->where('doc_type_id', $this->docType()->id))
            ->defaultSort('position')
            ->reorderable('position')
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label(__('Label'))
                    ->state(fn (DocField $f) => $f->fieldtype === FieldType::ColumnBreak ? '— '.__('Column') : $f->displayLabel())
                    ->weight(fn (DocField $f) => $f->fieldtype->isLayout() ? 'bold' : null)
                    ->description(fn (DocField $f) => $f->fieldname),
                TextColumn::make('fieldtype')->label(__('Type'))->formatStateUsing(fn (FieldType $state) => $state->label())->badge()->color('gray'),
                IconColumn::make('is_required')->label(__('Required'))->boolean(),
                IconColumn::make('is_hidden')->label(__('Hidden'))->boolean(),
                IconColumn::make('in_list_view')->label(__('In list'))->boolean(),
                IconColumn::make('in_filter')->label(__('Filter'))->boolean(),
                TextColumn::make('is_custom')->label(__('Origin'))
                    ->formatStateUsing(fn (bool $state, DocField $f) => $f->is_archived ? __('Removed') : ($state ? __('Custom') : __('Standard')))
                    ->badge()->color(fn (DocField $f) => $f->is_archived ? 'danger' : ($f->is_custom ? 'primary' : 'gray')),
            ])
            ->filters([
                TernaryFilter::make('is_archived')->label(__('Removed fields'))->default(false),
            ])
            ->recordActions([
                $this->editFieldAction(),
                Action::make('remove')->label(__('Remove'))->icon('heroicon-o-archive-box')->color('danger')
                    ->visible(fn (DocField $f) => $f->is_custom && ! $f->is_archived)
                    ->requiresConfirmation()
                    ->modalDescription(__('The field disappears from forms and lists. Its data is kept, and you can restore it later.'))
                    ->action(fn (DocField $f) => app(CustomFieldManager::class)->archive($f)),
                Action::make('restore')->label(__('Restore'))->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (DocField $f) => $f->is_archived && $f->is_custom)
                    ->action(fn (DocField $f) => app(CustomFieldManager::class)->restore($f)),
            ])
            ->headerActions([$this->addFieldAction(), $this->companyDefaultsAction()]);
    }

    /** @param  array<int|string>  $order */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        $names = DocField::query()->whereIn('id', $order)->pluck('fieldname', 'id');

        app(CustomFieldManager::class)->reorder($this->docType(), array_map(fn ($id) => $names[$id], $order));
    }

    private function addFieldAction(): Action
    {
        return Action::make('addField')
            ->label(__('Add field'))
            ->icon('heroicon-o-plus')
            ->modalHeading(__('Add a custom field to :doctype', ['doctype' => $this->docType()->displayLabel()]))
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('label')->label(__('Label'))->required()->maxLength(140),
                    Select::make('fieldtype')->label(__('Type'))->options(FieldType::dataTypeOptions())->required()->live()->default(FieldType::Data->value),
                ]),
                Textarea::make('options')->label(__('Choices (one per line)'))->rows(4)
                    ->visible(fn (Get $get) => $get('fieldtype') === FieldType::Select->value),
                Select::make('options')->label(__('Links to'))
                    ->options(fn () => DocType::query()->where('is_child', false)->get()->mapWithKeys(fn (DocType $d) => [$d->name => $d->displayLabel()]))
                    ->visible(fn (Get $get) => $get('fieldtype') === FieldType::Link->value),
                Select::make('insert_after')->label(__('Place after'))
                    ->options(fn () => $this->docType()->fields()->where('is_archived', false)->get()
                        ->mapWithKeys(fn (DocField $f) => [$f->fieldname => $f->displayLabel().' ('.$f->fieldname.')'])),
                TextInput::make('description')->label(__('Help text'))->maxLength(500),
                TextInput::make('default_value')->label(__('Default value'))->maxLength(500),
                Grid::make(2)->schema([
                    Toggle::make('is_required')->label(__('Required')),
                    Toggle::make('in_list_view')->label(__('Show in list')),
                    Toggle::make('in_filter')->label(__('Use as filter'))->helperText(__('Filters are indexed, so they stay fast with many records.')),
                    Toggle::make('is_indexed')->label(__('Fast sorting and search (index)')),
                ]),
            ])
            ->action(function (array $data) {
                try {
                    $field = app(CustomFieldManager::class)->add($this->docType(), $data);
                } catch (ValidationException $e) {
                    $this->rethrowForForm($e, 'mountedActions.0.data');
                }

                Notification::make()->success()->title(__('Field ":label" added.', ['label' => $field->displayLabel()]))->send();
            });
    }

    private function editFieldAction(): Action
    {
        return Action::make('editField')
            ->label(__('Edit'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (DocField $f) => ! $f->is_archived && $f->fieldtype !== FieldType::ColumnBreak)
            ->fillForm(fn (DocField $f) => [
                'label' => $f->label['en'] ?? $f->displayLabel(),
                'description' => $f->description['en'] ?? null,
                'default_value' => $f->default_value,
                'options' => $f->options,
                'is_required' => $f->is_required,
                'is_hidden' => $f->is_hidden,
                'in_list_view' => $f->in_list_view,
                'in_filter' => $f->in_filter,
                'is_indexed' => $f->is_indexed,
            ])
            ->schema(fn (DocField $f) => array_values(array_filter([
                TextInput::make('label')->label(__('Label (English)'))->required()->maxLength(140)
                    ->helperText(__('Kurdish and Arabic labels are added in the translation editor.')),
                $f->fieldtype->hasColumn() ? TextInput::make('description')->label(__('Help text'))->maxLength(500) : null,
                $f->fieldtype->hasColumn() ? TextInput::make('default_value')->label(__('Default value for everyone'))->maxLength(500) : null,
                $f->is_custom && $f->fieldtype === FieldType::Select ? Textarea::make('options')->label(__('Choices (one per line)'))->rows(4) : null,
                $f->fieldtype->hasColumn() ? Grid::make(2)->schema(array_values(array_filter([
                    Toggle::make('is_required')->label(__('Required')),
                    Toggle::make('is_hidden')->label(__('Hidden for everyone'))->helperText(__('Only optional fields can be hidden.')),
                    Toggle::make('in_list_view')->label(__('Show in list')),
                    Toggle::make('in_filter')->label(__('Use as filter'))->disabled(! $f->is_custom && ! $f->is_indexed)
                        ->helperText(! $f->is_custom && ! $f->is_indexed ? __('This standard field has no index yet, so it cannot be a filter.') : null),
                    $f->is_custom && $f->fieldtype->isIndexable() ? Toggle::make('is_indexed')->label(__('Fast sorting and search (index)')) : null,
                ]))) : null,
            ])))
            ->action(function (array $data, DocField $f) {
                if (! $f->fieldtype->hasColumn()) {
                    $data = ['label' => $data['label']];
                }
                if (! $f->is_custom) {
                    unset($data['options'], $data['is_indexed']);
                }
                if ($f->is_custom && ($data['in_filter'] ?? false) && $f->fieldtype->isIndexable()) {
                    $data['is_indexed'] = true;
                }

                try {
                    app(CustomFieldManager::class)->update($f, array_filter($data, fn ($v) => $v !== null) + ['default_value' => $data['default_value'] ?? null]);
                } catch (ValidationException $e) {
                    $this->rethrowForForm($e, 'mountedActions.0.data');
                }

                Notification::make()->success()->title(__('Field saved.'))->send();
            });
    }

    private function companyDefaultsAction(): Action
    {
        return Action::make('companyDefaults')
            ->label(__('Company defaults'))
            ->icon('heroicon-o-building-office')
            ->color('gray')
            ->modalDescription(__('Default values for everyone in one company. A user\'s own default wins.'))
            ->schema(fn () => [
                Select::make('company_id')->label(__('Company'))->required()->live()
                    ->options(Company::query()->orderBy('name')->pluck('name', 'id'))
                    ->afterStateUpdated(fn ($state, $set) => $set('defaults', $state
                        ? app(FieldDefaults::class)->at($this->docType(), DefaultScope::Company, (int) $state) : [])),
                Group::make($this->docType()->dataFields()
                    ->reject(fn (DocField $f) => $f->is_read_only || $f->fieldname === 'company_id')
                    ->map(fn (DocField $f) => DocumentForm::field($f)->markAsRequired(false))->all())
                    ->statePath('defaults')->columns(2),
            ])
            ->mountUsing(function ($schema) {
                $company = $this->user()->currentCompany()?->id;
                $schema->fill([
                    'company_id' => $company,
                    'defaults' => $company ? app(FieldDefaults::class)->at($this->docType(), DefaultScope::Company, $company) : [],
                ]);
            })
            ->action(function (array $data) {
                foreach ($data['defaults'] ?? [] as $fieldname => $value) {
                    app(FieldDefaults::class)->set($this->docType(), $fieldname, DefaultScope::Company, (int) $data['company_id'],
                        is_bool($value) ? ($value ? '1' : null) : ($value === null ? null : (string) $value));
                }

                Notification::make()->success()->title(__('Company defaults saved.'))->send();
            });
    }
}

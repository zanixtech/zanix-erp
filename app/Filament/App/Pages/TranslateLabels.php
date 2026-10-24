<?php

namespace App\Filament\App\Pages;

use App\Metadata\FieldType;
use App\Models\DocField;
use App\Models\DocType;
use App\Models\Language;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;

/**
 * Labels of this company's forms in each language (spec §4.3), including
 * custom fields. Standard labels already come translated from Zanix; a
 * value here replaces it for this company only.
 */
class TranslateLabels extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'settings/form-labels';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-language';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->is_admin;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.form-labels';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Form labels');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Form labels');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Translate the labels of your forms. Leave a box empty to use Zanix\'s own translation.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $languages = Language::enabled()->where('code', '!=', 'en');

        return $table
            ->query(fn () => DocField::query()->with('docType')
                ->where('is_archived', false)
                ->where('fieldtype', '!=', FieldType::ColumnBreak->value))
            ->defaultSort('doc_type_id')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('docType.name')->label(__('Form'))->formatStateUsing(fn ($state, DocField $r) => $r->docType->displayLabel()),
                TextColumn::make('english')->label('English')
                    ->state(fn (DocField $r) => $r->label['en'] ?? $r->fieldname)
                    ->description(fn (DocField $r) => $r->is_custom ? __('Custom field') : null),
                ...$languages->map(fn (Language $language) => TextInputColumn::make("label_{$language->code}")
                    ->label($language->native_name)
                    ->extraInputAttributes(['dir' => $language->direction])
                    ->placeholder(fn (DocField $r) => __($r->label['en'] ?? '', [], $language->code))
                    ->getStateUsing(fn (DocField $r) => $r->label[$language->code] ?? null)
                    ->updateStateUsing(function (DocField $record, ?string $state) use ($language) {
                        $label = $record->label ?? [];
                        filled($state) ? $label[$language->code] = trim($state) : Arr::forget($label, $language->code);
                        $record->update(['label' => $label]);

                        return $state;
                    }))->values()->all(),
            ])
            ->filters([
                SelectFilter::make('doc_type_id')->label(__('Form'))
                    ->options(fn () => DocType::query()->orderBy('id')->get()->mapWithKeys(fn (DocType $d) => [$d->id => $d->displayLabel()])),
            ]);
    }
}

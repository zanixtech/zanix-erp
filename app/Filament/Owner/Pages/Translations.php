<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\I18n\TranslationEditor;
use App\Models\Language;
use App\Models\OwnerUser;
use App\Models\TranslationKey;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

/**
 * The translation editor (spec §4.3): people write Kurdish and Arabic for
 * every string of the product, shared by all customers. Never
 * machine-translated (spec §2).
 */
class Translations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-language';

    #[Url]
    public string $locale = 'ckb';

    public static function canAccess(): bool
    {
        $user = auth('owner')->user();

        return $user instanceof OwnerUser && in_array($user->role, [OwnerRole::Owner, OwnerRole::Support], true);
    }

    public function mount(): void
    {
        if ($this->locale === 'en' || ! Language::query()->whereKey($this->locale)->exists()) {
            $this->locale = Language::query()->where('code', '!=', 'en')->orderBy('sort')->value('code') ?? 'ckb';
        }
    }

    public function updatedLocale(): void
    {
        $this->resetTable();
    }

    public function content(Schema $schema): Schema
    {
        $coverage = app(TranslationEditor::class)->coverage($this->locale);

        return $schema->components([
            Select::make('locale')->label(__('Language'))->live()->selectablePlaceholder(false)
                ->options(Language::query()->where('code', '!=', 'en')->orderBy('sort')->pluck('native_name', 'code')),
            Text::make(__(':percent% done: :translated of :total strings translated, :outdated out of date (the English changed since).', $coverage)),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        $locale = $this->locale;

        return $table
            ->query(fn () => TranslationKey::query()
                ->whereNotNull('last_seen_at')
                ->leftJoin('translations', fn ($join) => $join->on('translations.translation_key_id', '=', 'translation_keys.id')->where('translations.locale', $locale))
                ->select('translation_keys.*', 'translations.value as translated_value', 'translations.origin as translated_origin',
                    \DB::raw('(translations.id is not null and translations.source_hash <> translation_keys.source_hash) as is_outdated')))
            ->defaultSort('translation_keys.id')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('source')->label(__('English'))->wrap()->searchable(query: fn (Builder $query, string $search) => $query->where('translation_keys.source', 'ilike', "%{$search}%"))
                    ->description(fn (TranslationKey $r) => ($r->namespace ? "{$r->namespace}::" : '').($r->group === '*' ? '' : "{$r->group}.{$r->key}")),
                TextInputColumn::make('translated_value')->label(Language::query()->find($locale)?->native_name ?? $locale)
                    ->extraInputAttributes(['dir' => Language::directionOf($locale)])
                    ->getStateUsing(fn (TranslationKey $r) => $r->translated_value)
                    ->updateStateUsing(function (TranslationKey $record, ?string $state) use ($locale) {
                        try {
                            app(TranslationEditor::class)->save($record, $locale, $state, auth('owner')->user());
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->persistent()->send();
                        }

                        return $state;
                    }),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->state(fn (TranslationKey $r) => match (true) {
                        $r->translated_value === null => __('Missing'),
                        (bool) $r->is_outdated => __('Out of date'),
                        $r->translated_origin === 'file' => __('From Filament/Laravel'),
                        default => __('Done'),
                    })
                    ->color(fn (string $state) => match ($state) {
                        __('Missing') => 'danger', __('Out of date') => 'warning', __('Done') => 'success', default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->default('missing')
                    ->options(['missing' => __('Missing'), 'outdated' => __('Out of date'), 'done' => __('Translated')])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'missing' => $query->whereNull('translations.id'),
                        'outdated' => $query->whereNotNull('translations.id')->whereColumn('translations.source_hash', '!=', 'translation_keys.source_hash'),
                        'done' => $query->whereNotNull('translations.id')->whereColumn('translations.source_hash', 'translation_keys.source_hash'),
                        default => $query,
                    }),
                SelectFilter::make('source')->label(__('Part of the product'))
                    ->options(['zanix' => 'Zanix ERP', 'laravel' => __('Validation and system messages'), 'filament' => __('Screens (Filament)')])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'zanix' => $query->where('translation_keys.namespace', '')->where('translation_keys.group', '*'),
                        'laravel' => $query->where('translation_keys.namespace', '')->where('translation_keys.group', '!=', '*'),
                        'filament' => $query->where('translation_keys.namespace', 'like', 'filament%'),
                        default => $query,
                    }),
            ]);
    }
}

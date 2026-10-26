<?php

namespace App\Filament\Owner\Pages;

use App\Enums\OwnerRole;
use App\I18n\NumberWords;
use App\Models\Currency;
use App\Models\Language;
use App\Models\NumberWordRules;
use App\Models\OwnerUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * People write how each language says amounts in words, for "total in
 * words" on prints (spec §4.6). Never machine-translated.
 */
class NumberWordsEditor extends Page
{
    protected static ?string $slug = 'number-words';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hashtag';

    #[Url]
    public string $locale = 'ckb';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth('owner')->user();

        return $user instanceof OwnerUser && in_array($user->role, [OwnerRole::Owner, OwnerRole::Support], true);
    }

    public static function getNavigationLabel(): string
    {
        return __('Number words');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Amounts in words');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('How each language says amounts, for "total in words" on invoices, payments and cheques. Fill in the words; Zanix builds the sentences.');
    }

    public function mount(): void
    {
        $this->loadLocale();
    }

    public function updatedLocale(): void
    {
        $this->loadLocale();
    }

    private function loadLocale(): void
    {
        $rules = NumberWordRules::query()->find($this->locale)?->rules ?? [];
        $forms = fn ($f) => ['one' => $f['one'] ?? '', 'two' => $f['two'] ?? '', 'few' => $f['few'] ?? '', 'many' => $f['many'] ?? ''];

        $this->form->fill([
            'ones' => array_pad($rules['ones'] ?? [], 20, ''),
            'tens' => array_pad($rules['tens'] ?? [], 8, ''),
            'hundreds' => array_pad($rules['hundreds'] ?? [], 9, ''),
            'tens_first' => $rules['tens_first'] ?? true,
            'tens_joiner' => $rules['tens_joiner'] ?? ' ',
            'hundreds_joiner' => $rules['hundreds_joiner'] ?? ' ',
            'scale_joiner' => $rules['scale_joiner'] ?? ' ',
            'scales' => collect(['thousand', 'million', 'billion'])->mapWithKeys(fn ($s) => [$s => $forms($rules['scales'][$s] ?? [])])->all(),
            'amount_template' => $rules['amount_template'] ?? ':amount',
            'minor_template' => $rules['minor_template'] ?? ':major :minor',
            'currencies' => collect($rules['currencies'] ?? [])->map(fn ($c, $code) => ['code' => $code, 'major' => $forms($c['major'] ?? []), 'minor' => $forms($c['minor'] ?? [])])->values()->all(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('locale')->label(__('Language'))->live()->selectablePlaceholder(false)
                ->options(Language::query()->orderBy('sort')->pluck('native_name', 'code')),
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label(__('Save'))->submit('save')])]),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $dir = Language::directionOf($this->locale);
        $input = fn (string $name, string $label) => TextInput::make($name)->label($label)->extraInputAttributes(['dir' => $dir]);
        $forms = fn (string $path) => Grid::make(4)->schema([
            $input("{$path}.one", __('Exactly 1')),
            $input("{$path}.two", __('Exactly 2 (optional)')),
            $input("{$path}.few", __('3 to 10 (optional)')),
            $input("{$path}.many", __('Other counts')),
        ]);

        return $schema->statePath('data')->components([
            Section::make(__('Preview'))->schema([
                Text::make(fn (Get $get) => collect(app(NumberWords::class)->preview($this->rulesFromState($get)))
                    ->map(fn ($words, $n) => number_format((int) $n).' → '.($words ?: '…'))->implode(' · ')),
            ]),
            Section::make(__('Numbers'))->collapsible()->schema([
                Grid::make(5)->schema(collect(range(0, 19))->map(fn ($n) => $input("ones.{$n}", (string) $n)->required()->live(onBlur: true))->all()),
                Grid::make(4)->schema(collect(range(2, 9))->map(fn ($n) => $input('tens.'.($n - 2), (string) ($n * 10))->required()->live(onBlur: true))->all()),
                Grid::make(3)->schema(collect(range(1, 9))->map(fn ($n) => $input('hundreds.'.($n - 1), (string) ($n * 100))->required()->live(onBlur: true)
                    ->helperText($n === 1 ? __('Write the whole word as said alone, e.g. "one hundred" or «مائة».') : null))->all()),
            ]),
            Section::make(__('Joining words'))
                ->description(__('Include spaces where they belong, for example " و " or " and ".'))
                ->columns(2)->schema([
                    Toggle::make('tens_first')->label(__('Tens before ones (twenty-one); off for ones before tens (واحد وعشرون)'))->live(),
                    $input('tens_joiner', __('Between tens and ones'))->live(onBlur: true),
                    $input('hundreds_joiner', __('After hundreds'))->live(onBlur: true),
                    $input('scale_joiner', __('Between thousands, millions …'))->live(onBlur: true),
                ]),
            Section::make(__('Thousand, million, billion'))
                ->description(__('Optional forms are for languages like Arabic (ألف، ألفان، آلاف). Leave them empty to use "<number> <other counts>".'))
                ->schema([
                    Text::make(__('Thousand')), $forms('scales.thousand'),
                    Text::make(__('Million')), $forms('scales.million'),
                    Text::make(__('Billion')), $forms('scales.billion'),
                ]),
            Section::make(__('Amounts'))->schema([
                Grid::make(2)->schema([
                    $input('amount_template', __('Whole sentence'))->required()->helperText(__(':amount is the amount with its currency, e.g. ":amount only" or «فقط :amount لا غير».')),
                    $input('minor_template', __('With fils or cents'))->required()->helperText(__(':major and :minor, e.g. ":major and :minor".')),
                ]),
                Repeater::make('currencies')->label(__('Currency names'))->addActionLabel(__('Add currency'))
                    ->schema([
                        Select::make('code')->label(__('Currency'))->required()->searchable()
                            ->options(fn () => Currency::query()->orderBy('code')->pluck('code', 'code')),
                        Text::make(__('Main unit (dinar, dollar)')), $forms('major'),
                        Text::make(__('Small unit (fils, cent)')), $forms('minor'),
                    ]),
            ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $forms = fn (array $f) => array_map(fn ($v) => (string) ($v ?? ''), array_merge(['one' => '', 'two' => '', 'few' => '', 'many' => ''], $f));

        NumberWordRules::query()->updateOrCreate(['locale' => $this->locale], [
            'rules' => [
                'ones' => array_values($state['ones']),
                'tens' => array_values($state['tens']),
                'hundreds' => array_values($state['hundreds']),
                'tens_first' => (bool) $state['tens_first'],
                'tens_joiner' => (string) $state['tens_joiner'],
                'hundreds_joiner' => (string) $state['hundreds_joiner'],
                'scale_joiner' => (string) $state['scale_joiner'],
                'scales' => array_map($forms, $state['scales']),
                'amount_template' => $state['amount_template'],
                'minor_template' => $state['minor_template'],
                'currencies' => collect($state['currencies'] ?? [])->mapWithKeys(fn ($c) => [$c['code'] => ['major' => $forms($c['major'] ?? []), 'minor' => $forms($c['minor'] ?? [])]])->all(),
            ],
            'updated_by' => auth('owner')->id(),
        ]);

        Notification::make()->success()->title(__('Saved. Prints in this language now show amounts in words.'))->send();
    }

    /** Rules from the unsaved form, for the live preview. */
    private function rulesFromState(Get $get): array
    {
        return [
            'ones' => array_values((array) $get('ones')),
            'tens' => array_values((array) $get('tens')),
            'hundreds' => array_values((array) $get('hundreds')),
            'tens_first' => (bool) $get('tens_first'),
            'tens_joiner' => (string) $get('tens_joiner'),
            'hundreds_joiner' => (string) $get('hundreds_joiner'),
            'scale_joiner' => (string) $get('scale_joiner'),
            'scales' => (array) $get('scales'),
        ];
    }
}

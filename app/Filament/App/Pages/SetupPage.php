<?php

namespace App\Filament\App\Pages;

use App\Models\Company;
use App\Models\Currency;
use App\Setup\SampleData;
use App\Setup\SetupWizard;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Setup (spec §5.1): the wizard a new customer finishes after signup, and
 * afterwards the place to delete the sample data. Administrators only.
 */
class SetupPage extends Page
{
    protected static ?string $slug = 'setup';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->is_admin && (SetupWizard::pending() || SampleData::exists());
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'setup';
    }

    public function getTitle(): string|Htmlable
    {
        return SetupWizard::pending() ? __('Welcome to Zanix: let\'s set up your company') : __('Sample data');
    }

    public function mount(): void
    {
        $company = Company::query()->orderBy('id')->firstOrFail();
        $this->form->fill([
            'name' => $company->name, 'tax_id' => $company->tax_id, 'taxes_enabled' => (bool) $company->taxes_enabled,
            'currency_id' => $company->default_currency_id, 'stock_valuation_method' => $company->stock_valuation_method ?: 'FIFO',
            'owners' => [['partner_name' => auth()->user()->name, 'share_percent' => 100]], 'sample_data' => false,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        if (! SetupWizard::pending()) {
            return $schema->components([]);
        }

        return $schema->statePath('data')->components([
            Wizard::make([
                Step::make(__('Company'))->icon('heroicon-o-building-office')->columns(2)->schema([
                    TextInput::make('name')->label(__('Company name'))->required()->maxLength(140)
                        ->helperText(__('As it should appear on invoices.')),
                    TextInput::make('tax_id')->label(__('Tax ID'))->maxLength(40)
                        ->helperText(__('The unified tax number issued by the tax office. Leave empty if you don\'t have one.')),
                    Select::make('currency_id')->label(__('Main currency'))->required()->searchable()
                        ->options(fn () => Currency::query()->orderByDesc('is_enabled')->orderBy('code')->get()->mapWithKeys(fn ($c) => [$c->id => $c->code.' · '.$c->currency_name]))
                        ->helperText(__('Your books are kept in this currency. You can still buy and sell in others.')),
                    Select::make('stock_valuation_method')->label(__('Costing method'))->required()->selectablePlaceholder(false)
                        ->options(['FIFO' => __('FIFO: first in, first out'), 'Moving Average' => __('Moving average')])
                        ->helperText(__('How the cost of goods sold is worked out. FIFO suits most shops; ask your accountant if unsure.')),
                    Toggle::make('taxes_enabled')->label(__('We charge tax on sales'))
                        ->helperText(__('Off: no taxes are added to your documents. You can turn it on later.')),
                ]),
                Step::make(__('Owners'))->icon('heroicon-o-users')->afterValidation(function (Get $get) {
                    try {
                        SetupWizard::checkShares(array_values($get('owners') ?? []));
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();
                        throw new Halt;
                    }
                })->schema([
                    Text::make(__('Who owns the business, and each owner\'s share of the profit? For example two owners at 50% each. Each owner gets a capital account and a withdrawal account in the chart.')),
                    Repeater::make('owners')->hiddenLabel()->minItems(1)->defaultItems(1)->columns(2)
                        ->addActionLabel(__('Add another owner'))
                        ->schema([
                            TextInput::make('partner_name')->label(__('Owner name'))->required()->maxLength(140),
                            TextInput::make('share_percent')->label(__('Share (%)'))->required()->numeric()->minValue(0.001)->maxValue(100)->suffix('%'),
                        ]),
                ]),
                Step::make(__('Sample data'))->icon('heroicon-o-beaker')->schema([
                    Toggle::make('sample_data')->label(__('Add sample items and customers to try things out'))
                        ->helperText(__('Eight appliances with prices and barcodes, four customers and a supplier. You can delete them all later from the banner at the top.')),
                    Text::make(__('That\'s all. Press "Finish" to start using Zanix. Everything here can be changed later in Settings.')),
                ]),
            ])->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit">{{ $label }}</x-filament::button>', ['label' => __('Finish')]))),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        if (! SetupWizard::pending()) {
            return $schema->components([
                Section::make(__('Sample data'))->schema([
                    Text::make(__('This company has the sample items, customers and supplier added during setup. Delete them when you no longer need them. Any that are already used on a document are kept.')),
                    Actions::make([
                        Action::make('deleteSample')->label(__('Delete the sample data'))->color('danger')->requiresConfirmation()->action('deleteSample'),
                    ]),
                ]),
            ]);
        }

        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('finish'),
        ]);
    }

    public function finish(): void
    {
        $state = $this->form->getState();

        try {
            app(SetupWizard::class)->finish(auth()->user(), $state, array_values($state['owners'] ?? []), (bool) ($state['sample_data'] ?? false));
        } catch (ValidationException $e) {
            Notification::make()->danger()->persistent()->title(__('Setup is not finished yet.'))->body(collect($e->errors())->flatten()->first())->send();

            return;
        }

        Notification::make()->success()->title(__('Your company is ready.'))->send();
        $this->redirect(filament()->getUrl());
    }

    public function deleteSample(): void
    {
        ['deleted' => $deleted, 'kept' => $kept] = app(SampleData::class)->delete(auth()->user());

        Notification::make()->success()->title(__('Deleted :count sample records.', ['count' => $deleted]))
            ->body($kept ? __(':count are used on documents, so they were kept. Cancel or delete those documents, then try again.', ['count' => $kept]) : null)->send();
        $this->redirect($kept ? static::getUrl() : filament()->getUrl());
    }
}

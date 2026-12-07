<?php

namespace App\Filament\App\Pages;

use App\Filament\Forms\FilamentInputs;
use App\Filament\MovedToReact;
use App\Models\Language;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportExporter;
use App\Reports\ReportRegistry;
use App\Reports\ReportResult;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One page for every fixed report: filters, the table, CSV and PDF. */
class ReportPage extends Page
{
    use MovedToReact;

    protected string $view = 'filament.app.pages.report';

    protected static ?string $slug = 'reports/{report}';

    public string $report;

    /** @var array<string, mixed> */
    public ?array $filters = [];

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'reports.show';
    }

    public function mount(string $report): void
    {
        $found = ReportRegistry::find($report);
        abort_unless($found && ReportRegistry::canOpen(auth()->user(), $found), 404);

        $this->report = $report;
        $this->form->fill($found->defaults($this->user()));
    }

    public function getTitle(): string|Htmlable
    {
        return $this->definition()->label();
    }

    public function getSubheading(): ?string
    {
        return $this->definition()->description();
    }

    public function definition(): Report
    {
        return ReportRegistry::find($this->report);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('filters')->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->components(FilamentInputs::components($this->definition()->filters($this->user()), live: true));
    }

    /** @return array{result: ?ReportResult, error: ?string} */
    public function output(): array
    {
        try {
            return ['result' => $this->definition()->run($this->form->getRawState(), $this->user()), 'error' => null];
        } catch (ValidationException $e) {
            return ['result' => null, 'error' => collect($e->errors())->flatten()->first()];
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('csv')->label(__('Export CSV'))->icon('heroicon-o-table-cells')->color('gray')
                ->action(fn () => $this->download('csv')),
            Action::make('pdf')->label(__('Download PDF'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->modalHeading(__('Download PDF'))->modalSubmitActionLabel(__('Download'))->modalWidth('sm')
                ->schema([
                    Select::make('locale')->label(__('Print language'))->required()->selectablePlaceholder(false)
                        ->options(fn () => Language::enabled()->pluck('native_name', 'code')->all())->default(app()->getLocale())
                        ->helperText(__('Headings print in this language; account names print as they are in the chart.')),
                ])
                ->action(fn (array $data) => $this->download('pdf', $data['locale'] ?? null)),
        ];
    }

    /** Any report prints in any enabled language, whatever the screen language (spec §4.6). */
    public function download(string $format, ?string $locale = null): ?StreamedResponse
    {
        $screen = app()->getLocale();
        $locale = $locale && Language::isEnabled($locale) ? $locale : $screen;
        $exporter = app(ReportExporter::class);
        $name = $this->report.'-'.now()->format('Ymd-His');

        app()->setLocale($locale);
        try {
            $result = $this->definition()->export($this->form->getRawState(), $this->user());
            $content = $format === 'pdf' ? $exporter->pdf($this->definition(), $result, $locale) : $exporter->csv($result);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        } finally {
            app()->setLocale($screen);
        }

        return response()->streamDownload(fn () => print ($content), "{$name}.{$format}",
            ['Content-Type' => $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8']);
    }

    /** @return list<NavigationItem> one item per report the user may open */
    public static function getNavigationItems(): array
    {
        if (! tenancy()->initialized) {
            return [];
        }

        return collect(ReportRegistry::all())
            ->filter(fn (Report $report) => ReportRegistry::canOpen(auth()->user(), $report))
            ->map(fn (Report $report, string $key) => NavigationItem::make($report->label())
                ->group(__('Reports'))
                ->url(static::getUrl(['report' => $key]))
                ->isActiveWhen(fn () => request()->route('report') === $key))
            ->values()->all();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}

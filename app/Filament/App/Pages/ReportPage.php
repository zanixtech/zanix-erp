<?php

namespace App\Filament\App\Pages;

use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportExporter;
use App\Reports\ReportRegistry;
use App\Reports\ReportResult;
use Filament\Actions\Action;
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
            ->components($this->definition()->filters($this->user()));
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
                ->action(fn () => $this->download('pdf')),
        ];
    }

    public function download(string $format): ?StreamedResponse
    {
        try {
            $result = $this->definition()->export($this->form->getRawState(), $this->user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return null;
        }

        $exporter = app(ReportExporter::class);
        $name = $this->report.'-'.now()->format('Ymd-His');

        return $format === 'pdf'
            ? response()->streamDownload(fn () => print ($exporter->pdf($this->definition(), $result, app()->getLocale())), "{$name}.pdf", ['Content-Type' => 'application/pdf'])
            : response()->streamDownload(fn () => print ($exporter->csv($result)), "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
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
                ->icon('heroicon-o-document-chart-bar')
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

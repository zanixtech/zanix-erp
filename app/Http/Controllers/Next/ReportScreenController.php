<?php

namespace App\Http\Controllers\Next;

use App\Forms\Input;
use App\Metadata\LinkOptions;
use App\Models\Language;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportExporter;
use App\Reports\ReportRegistry;
use App\Reports\ReportResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A fixed report on the React screens (spec §3, §5): the same filters, results,
 * permissions and exports as the Filament report page, from the same Report
 * class. The filters live in the address, so a report can be bookmarked and
 * shared; everything that depends on them (options, which fields show, the
 * fields a change resets) is worked out here, not in the browser.
 */
final class ReportScreenController
{
    public function show(Request $request, string $subdomain, string $report): Response|RedirectResponse
    {
        $definition = $this->open($request, $report);
        $inputs = $definition->filters($request->user());
        $values = $this->values($request, $definition, $inputs);

        // One filter changed: set the ones that follow from it (e.g. a new company clears the fiscal year), then show that address.
        if (is_string($changed = $request->query('changed'))) {
            return redirect()->to($this->url($report, Input::changed($inputs, $changed, $values)));
        }

        try {
            $result = $this->table($definition->run($values, $request->user()));
            $error = null;
        } catch (ValidationException $e) {
            [$result, $error] = [null, collect($e->errors())->flatten()->first()];
        }

        return Inertia::render('Reports/Show', [
            'report' => ['key' => $report, 'label' => $definition->label(), 'description' => $definition->description()],
            'fields' => array_map(fn (Input $input) => $input->toArray($values) + ['value' => $values[$input->name] ?? null], $inputs),
            'values' => $values,
            'result' => $result,
            'error' => $error,
            'classicUrl' => '/reports/'.$report,
        ]);
    }

    /** Search a filter that picks a record (e.g. a customer); only the report's own link filters answer. */
    public function options(Request $request, string $subdomain, string $report, string $field): JsonResponse
    {
        $input = collect($this->open($request, $report)->filters($request->user()))->first(fn (Input $input) => $input->name === $field && $input->link !== null);
        abort_unless($input, 404);

        return response()->json(collect(app(LinkOptions::class)->search($input->link, (string) $request->query('q')))
            ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values());
    }

    /** CSV or PDF of everything; a PDF prints in any enabled language, whatever the screen language (spec §4.6). */
    public function export(Request $request, string $subdomain, string $report, string $format): StreamedResponse|RedirectResponse
    {
        abort_unless(in_array($format, ['csv', 'pdf'], true), 404);
        $definition = $this->open($request, $report);
        $values = $this->values($request, $definition, $definition->filters($request->user()));
        $screen = app()->getLocale();
        $locale = is_string($asked = $request->query('locale')) && Language::isEnabled($asked) ? $asked : $screen;
        $exporter = app(ReportExporter::class);

        app()->setLocale($locale);
        try {
            $result = $definition->export($values, $request->user());
            $content = $format === 'pdf' ? $exporter->pdf($definition, $result, $locale) : $exporter->csv($result);
        } catch (ValidationException) {
            // The report screen shows the same message next to the filters.
            return redirect()->to($this->url($report, $values));
        } finally {
            app()->setLocale($screen);
        }

        return response()->streamDownload(fn () => print ($content), $report.'-'.now()->format('Ymd-His').'.'.$format,
            ['Content-Type' => $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8']);
    }

    private function open(Request $request, string $key): Report
    {
        $report = ReportRegistry::find($key);
        /** @var User $user */
        $user = $request->user();
        abort_unless($report && ReportRegistry::canOpen($user, $report), 404);

        return $report;
    }

    /**
     * The filters: what the address says, otherwise the report's defaults. A
     * filter emptied on purpose stays empty.
     *
     * @param  list<Input>  $inputs
     * @return array<string, mixed>
     */
    private function values(Request $request, Report $report, array $inputs): array
    {
        $defaults = $report->defaults($request->user());
        $values = [];
        foreach ($inputs as $input) {
            $default = array_key_exists($input->name, $defaults) ? $defaults[$input->name]
                : ($input->default instanceof \Closure ? ($input->default)() : $input->default);
            $value = $request->query->has($input->name) ? $request->query($input->name) : $default;
            $values[$input->name] = match (true) {
                $input->type === Input::TOGGLE => filter_var($value, FILTER_VALIDATE_BOOL),
                $value === '' => null,
                default => $value,
            };
        }

        return $values;
    }

    /** @param  array<string, mixed>  $values */
    private function url(string $report, array $values): string
    {
        $query = array_map(fn ($v) => is_bool($v) ? (int) $v : ($v ?? ''), $values);

        return url('next/reports/'.$report).($query ? '?'.http_build_query($query) : '');
    }

    /** The table as the screen shows it: amounts formatted exactly as on the Filament page and in the PDF. */
    private function table(ReportResult $result): array
    {
        $cells = fn (array $row) => array_map(fn (array $c) => ReportExporter::cell($row, $c, $result), $result->columns);
        $voucher = array_search('voucher', array_column($result->columns, 'key'), true);

        return [
            'columns' => array_map(fn (array $c) => ['label' => $c['label'], 'numeric' => ($c['type'] ?? '') === 'currency'], $result->columns),
            'rows' => array_map(fn (array $row) => [
                'cells' => $cells($row),
                'indent' => (int) ($row['_indent'] ?? 0),
                'bold' => ! empty($row['_bold']),
                // A row's voucher opens its document (still on the current interface).
                'link' => ! empty($row['_url']) && $voucher !== false ? ['column' => $voucher, 'url' => $row['_url']] : null,
            ], $result->rows),
            'totals' => $result->totals ? $cells($result->totals) : null,
            'notes' => $result->notes,
            'subtitle' => $result->subtitle,
            'currency' => $result->currency,
        ];
    }
}

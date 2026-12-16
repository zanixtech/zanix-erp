<?php

namespace App\Http\Controllers\Api;

use App\Api\DocumentSerializer;
use App\Forms\Input;
use App\Metadata\DocumentActions;
use App\Metadata\FormCalculation;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Reports\Report;
use App\Reports\ReportExporter;
use App\Reports\ReportRegistry;
use App\Reports\ReportResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the web form does beyond saving, for apps (spec §9.3): a doc type's
 * own buttons ("Add payment", "Receive" ...), the live totals while a
 * document is typed, and the fixed reports. Same rules and messages as the
 * screens: they share DocumentActions, FormCalculation and the reports.
 */
class DocumentToolsController
{
    public function __construct(
        private readonly DocumentActions $actions,
        private readonly DocumentSerializer $serializer,
        private readonly Permissions $permissions,
    ) {}

    /** The buttons the signed-in person sees on this document now, with their questions. */
    public function actions(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        [$docType, $document, $user] = $this->find($request, $doctype, $id);

        return response()->json(['data' => array_map(fn ($a) => $this->actions->describe($a, $document), $this->actions->available($docType, $document, $user))]);
    }

    /** Presses a button, answering its questions as data.<name>. */
    public function runAction(Request $request, string $subdomain, string $doctype, int $id, string $name): JsonResponse
    {
        [$docType, $document, $user] = $this->find($request, $doctype, $id);
        $action = $this->actions->find($docType, $document, $user, $name);
        [$result, $url] = $this->actions->run($action, $document, $user, $this->actions->answers($request, $action, $document));

        return response()->json([
            'message' => $action->success ?: __('Done.'),
            'data' => $this->serializer->document($result->fresh() ?? $result),
            'doctype' => $result->docType()->name,
            'url' => $url,
        ]);
    }

    /**
     * What saving would work out for these values, without saving: line
     * amounts, totals, taxes, outstanding ... Send the document as for create.
     */
    public function calculate(Request $request, string $subdomain, string $doctype, FormCalculation $calculation): JsonResponse
    {
        $docType = DocType::query()->with('fields')->where('name', $doctype)->where('is_child', false)->first();
        abort_unless($docType, 404, __('There is no document type ":doctype". GET /api/v1/doctypes lists them.', ['doctype' => $doctype]));
        $user = $this->user($request);
        $this->permissions->authorize($user, $docType, PermissionType::Read);

        $answer = $calculation->for($docType, $request->json()->all() ?: $request->all(), $user);

        return response()->json(['data' => array_map(fn (array $part) => (object) $part, $answer)]);
    }

    /** The fixed reports the signed-in person may open, with their filters. */
    public function reports(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['data' => collect(ReportRegistry::all())
            ->filter(fn (Report $report) => ReportRegistry::canOpen($user, $report))
            ->map(fn (Report $report, string $key) => [
                'key' => $key,
                'label' => $report->label(),
                'description' => $report->description(),
                'filters' => array_map(fn (Input $input) => $input->toArray($report->values([], $user)), $report->filters($user)),
            ])->values()]);
    }

    /**
     * Runs a report: filters as query parameters (?customer_id=12&from_date=...),
     * the report's defaults for the rest. Every row, as CSV and PDF have them;
     * amounts stay exact strings.
     */
    public function report(Request $request, string $subdomain, string $key): JsonResponse
    {
        $user = $this->user($request);
        $report = ReportRegistry::find($key);
        abort_unless($report && ReportRegistry::canOpen($user, $report), 404, __('There is no report ":report", or you can\'t open it. GET /api/v1/reports lists yours.', ['report' => $key]));

        $filters = $report->values($request->query(), $user);
        $result = $report->export($filters, $user);

        return response()->json(['data' => [
            'key' => $key,
            'label' => $report->label(),
            'filters' => $filters,
            'columns' => $result->columns,
            'rows' => array_map(fn (array $row) => $this->row($row, $result), $result->rows),
            'totals' => $result->totals ? $this->row($result->totals, $result) : null,
            'currency' => $result->currency,
            'subtitle' => $result->subtitle,
            'notes' => $result->notes,
        ]]);
    }

    /**
     * A row by column key, exact values; "display" holds what the screen shows.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function row(array $row, ReportResult $result): array
    {
        $values = [];
        $display = [];
        foreach ($result->columns as $column) {
            $values[$column['key']] = $row[$column['key']] ?? null;
            $display[$column['key']] = ReportExporter::cell($row, $column, $result);
        }

        return $values + array_filter([
            '_display' => $display,
            '_indent' => (int) ($row['_indent'] ?? 0) ?: null,
            '_bold' => ! empty($row['_bold']) ?: null,
        ]);
    }

    /** @return array{0: DocType, 1: Document, 2: User} */
    private function find(Request $request, string $doctype, int $id): array
    {
        $user = $this->user($request);
        $docType = DocType::query()->with('fields')->where('name', $doctype)->where('is_child', false)->first();
        abort_unless($docType, 404, __('There is no document type ":doctype". GET /api/v1/doctypes lists them.', ['doctype' => $doctype]));
        $this->permissions->authorize($user, $docType, PermissionType::Read);
        $document = $this->permissions->canSee($user, $docType, $id) ? Document::for($docType)->newQuery()->find($id) : null;
        abort_unless($document, 404, __('There is no :doctype with id :id, or you don\'t have access to it.', ['doctype' => $docType->displayLabel(), 'id' => $id]));

        return [$docType, $document, $user];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}

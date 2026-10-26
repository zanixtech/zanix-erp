<?php

namespace App\Http\Controllers\Api;

use App\Api\DocumentQuery;
use App\Api\DocumentSerializer;
use App\Attachments\AttachmentService;
use App\Audit\ActivityPresenter;
use App\Audit\AuditTrail;
use App\Metadata\DocumentService;
use App\Models\Attachment;
use App\Models\DocType;
use App\Models\Document;
use App\Models\DocumentActivity;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\PrintRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The open API for every doc type (spec §3, §4.13), generated from metadata
 * like the screens. Same permissions, restrictions, validation and messages
 * as the UI, because every write goes through DocumentService.
 */
class DocumentController
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly DocumentSerializer $serializer,
        private readonly Permissions $permissions,
    ) {}

    public function docTypes(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['data' => DocType::query()->with('fields')->where('is_child', false)->orderBy('id')->get()
            ->filter(fn (DocType $d) => $this->permissions->can($user, $d, PermissionType::Read))
            ->map(fn (DocType $d) => $this->serializer->docType($d))->values()]);
    }

    public function docType(Request $request, string $subdomain, string $doctype): JsonResponse
    {
        return response()->json(['data' => $this->serializer->docType($this->docTypeFor($request, $doctype, PermissionType::Read))]);
    }

    public function index(Request $request, string $subdomain, string $doctype, DocumentQuery $query): JsonResponse
    {
        $docType = $this->docTypeFor($request, $doctype, PermissionType::Read);
        $page = $query->build($docType, $request, $this->user($request))->paginate($query->perPage($request))->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Document $d) => $this->serializer->document($d, withRows: false)),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'links' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
        ]);
    }

    public function show(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        return response()->json(['data' => $this->serializer->document($this->find($request, $doctype, $id, PermissionType::Read))]);
    }

    public function store(Request $request, string $subdomain, string $doctype): JsonResponse
    {
        $docType = $this->docTypeFor($request, $doctype, PermissionType::Create);
        $document = $this->documents->create($docType, $request->json()->all() ?: $request->all(), $this->user($request), $request->query('naming_series'));

        return response()->json(['data' => $this->serializer->document($document)], 201);
    }

    public function update(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        $document = $this->documents->update($this->find($request, $doctype, $id, PermissionType::Read), $request->json()->all() ?: $request->all(), $this->user($request));

        return response()->json(['data' => $this->serializer->document($document)]);
    }

    public function destroy(Request $request, string $subdomain, string $doctype, int $id): Response
    {
        $this->documents->delete($this->find($request, $doctype, $id, PermissionType::Read), $this->user($request));

        return response()->noContent();
    }

    public function submit(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        return response()->json(['data' => $this->serializer->document($this->documents->submit($this->find($request, $doctype, $id, PermissionType::Read), $this->user($request)))]);
    }

    public function cancel(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        return response()->json(['data' => $this->serializer->document($this->documents->cancel($this->find($request, $doctype, $id, PermissionType::Read), $this->user($request)))]);
    }

    public function amend(Request $request, string $subdomain, string $doctype, int $id): JsonResponse
    {
        return response()->json(['data' => $this->serializer->document($this->documents->amend($this->find($request, $doctype, $id, PermissionType::Read), $this->user($request)))], 201);
    }

    public function activity(Request $request, string $subdomain, string $doctype, int $id, AuditTrail $audit, ActivityPresenter $presenter): JsonResponse
    {
        $document = $this->find($request, $doctype, $id, PermissionType::Read);

        return response()->json(['data' => $audit->for($document, 100)->map(fn (DocumentActivity $a) => [
            'action' => $a->action,
            'user' => $a->user?->only(['id', 'name', 'email']),
            'details' => $a->details,
            'text' => $presenter->lines($a),
            'at' => $a->created_at->toIso8601String(),
        ])]);
    }

    public function attachments(Request $request, string $subdomain, string $doctype, int $id, AttachmentService $attachments): JsonResponse
    {
        $document = $this->find($request, $doctype, $id, PermissionType::Read);

        return response()->json(['data' => $attachments->for($document)->map(fn (Attachment $a) => $this->attachment($a))]);
    }

    public function attach(Request $request, string $subdomain, string $doctype, int $id, AttachmentService $attachments): JsonResponse
    {
        $request->validate(['file' => ['required', 'file']], ['file.required' => __('Send the file in a "file" field (multipart/form-data).')]);
        $attachment = $attachments->store($this->find($request, $doctype, $id, PermissionType::Read), $request->file('file'), $this->user($request));

        return response()->json(['data' => $this->attachment($attachment)], 201);
    }

    public function pdf(Request $request, string $subdomain, string $doctype, int $id, PrintRenderer $renderer): Response
    {
        $document = $this->find($request, $doctype, $id, PermissionType::Read);
        $format = is_numeric($request->query('format')) ? PrintFormat::query()->where('doc_type_id', $document->docType()->id)->findOrFail((int) $request->query('format')) : null;
        $locale = Language::isEnabled($request->query('lang')) ? $request->query('lang') : app()->getLocale();

        $pdf = $renderer->pdf($document, $format, $locale);
        $renderer->logPrinted($document, $format, $locale, $this->user($request));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($document->docType()->displayLabel().' '.$document->title()).'.pdf"',
        ]);
    }

    private function attachment(Attachment $a): array
    {
        return [
            'id' => $a->id, 'file_name' => $a->file_name, 'mime_type' => $a->mime_type, 'size' => $a->size,
            'url' => route('zanix.attachment', ['attachment' => $a->id]), 'created_at' => $a->created_at->toIso8601String(),
        ];
    }

    private function docTypeFor(Request $request, string $doctype, PermissionType $permission): DocType
    {
        $docType = DocType::query()->with('fields')->where('name', $doctype)->where('is_child', false)->first();
        abort_unless($docType, 404, __('There is no document type ":doctype". GET /api/v1/doctypes lists them.', ['doctype' => $doctype]));
        $this->permissions->authorize($this->user($request), $docType, $permission);

        return $docType;
    }

    private function find(Request $request, string $doctype, int $id, PermissionType $permission): Document
    {
        $docType = $this->docTypeFor($request, $doctype, $permission);
        $document = $this->permissions->canSee($this->user($request), $docType, $id) ? Document::for($docType)->newQuery()->find($id) : null;
        abort_unless($document, 404, __('There is no :doctype with id :id, or you don\'t have access to it.', ['doctype' => $docType->displayLabel(), 'id' => $id]));

        return $document;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}

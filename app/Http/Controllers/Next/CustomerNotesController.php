<?php

namespace App\Http\Controllers\Next;

use App\Http\Middleware\NormalizeDigits;
use App\Models\CustomerNote;
use App\Models\CustomerPrivateDetail;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\CustomerNotes;
use App\Selling\CustomerPrivateDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Notes tab of a customer's page. Answers are JSON, so nothing typed here
 * is kept in the session when it has a mistake; the page then reloads the tab.
 */
final class CustomerNotesController
{
    public function __construct(private readonly Permissions $permissions, private readonly CustomerNotes $notes, private readonly CustomerPrivateDetails $private) {}

    public function saveNote(Request $request, string $subdomain, int $id, ?int $note = null): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        $this->checkFiles($request, ['body' => ['nullable', 'string', 'max:'.CustomerNotes::MAX_LENGTH]], ['body' => __('Note')]);
        $this->notes->save($customer, $note ? $this->note($id, $note) : null, $request->input('body'), $request->file('files') ?? [], $this->removed($request), $user);

        return response()->json(['ok' => true]);
    }

    public function pinNote(Request $request, string $subdomain, int $id, int $note): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        $this->notes->pin($customer, $this->note($id, $note), $request->boolean('pinned'), $user);

        return response()->json(['ok' => true]);
    }

    public function deleteNote(Request $request, string $subdomain, int $id, int $note): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        $this->notes->delete($customer, $this->note($id, $note), $user);

        return response()->json(['ok' => true]);
    }

    public function savePrivate(Request $request, string $subdomain, int $id, ?int $detail = null): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        abort_unless(CustomerPrivateDetails::visibleTo($user), 404);
        $this->checkFiles($request);
        $data = $request->only(['kind', 'title', 'url', 'username', 'details']) + ['secret' => $request->input(NormalizeDigits::AS_TYPED)];
        $this->private->save($customer, $detail ? $this->detail($id, $detail) : null, $data, $request->file('files') ?? [], $this->removed($request), $user);

        return response()->json(['ok' => true]);
    }

    public function reveal(Request $request, string $subdomain, int $id, int $detail): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        abort_unless(CustomerPrivateDetails::visibleTo($user), 404);

        return response()->json($this->private->reveal($customer, $this->detail($id, $detail), $user))->header('Cache-Control', 'no-store, private');
    }

    public function deletePrivate(Request $request, string $subdomain, int $id, int $detail): JsonResponse
    {
        [$customer, $user] = $this->open($request, $id);
        abort_unless(CustomerPrivateDetails::visibleTo($user), 404);
        $this->private->delete($customer, $this->detail($id, $detail), $user);

        return response()->json(['ok' => true]);
    }

    /** @return array{0: Document, 1: User} the customer, for someone who may open them; writing is checked by what is done */
    private function open(Request $request, int $id): array
    {
        $docType = DocType::named('customer');
        /** @var User $user */
        $user = $request->user();
        try {
            $this->permissions->authorize($user, $docType, PermissionType::Read);
            in_array($request->route()->getActionMethod(), ['saveNote', 'pinNote', 'deleteNote'], true) && $this->permissions->authorize($user, $docType, PermissionType::Write);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
        abort_unless($this->permissions->canSee($user, $docType, $id), 404);

        return [Document::for($docType)->newQuery()->findOrFail($id), $user];
    }

    private function note(int $customer, int $id): CustomerNote
    {
        return CustomerNote::query()->where('customer_id', $customer)->findOrFail($id);
    }

    private function detail(int $customer, int $id): CustomerPrivateDetail
    {
        return CustomerPrivateDetail::query()->where('customer_id', $customer)->findOrFail($id);
    }

    private function checkFiles(Request $request, array $rules = [], array $names = []): void
    {
        $request->validate($rules + ['files' => ['array', 'max:20'], 'files.*' => ['file'], 'remove' => ['array'], 'remove.*' => ['integer']], [], $names + ['files' => __('Attachments'), 'files.*' => __('File')]);
    }

    /** @return list<int> */
    private function removed(Request $request): array
    {
        return array_map(intval(...), array_values((array) $request->input('remove', [])));
    }
}

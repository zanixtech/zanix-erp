<?php

namespace App\Http\Controllers\Next;

use App\Documents\DocumentList;
use App\Filament\App\Pages\CustomizeForm;
use App\Forms\Input;
use App\Metadata\LinkOptions;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The list of any doc type on the React screens (spec §3, §4.2): the same
 * columns, search, sorting, filters and permissions as the Filament list,
 * from App\Documents\DocumentList. Everything is in the address, so a
 * filtered list can be bookmarked and shared.
 */
final class DocumentListController
{
    public function index(Request $request, string $subdomain, string $doctype): Response
    {
        [$docType, $user] = $this->open($request, $doctype);
        $list = new DocumentList($docType, $user);
        $filters = $list->filters();
        $values = collect($filters)->mapWithKeys(fn (Input $input) => [$input->name => $this->given($request->query($input->name))])->all();

        $page = $list->page(
            search: $this->given($request->query('q')),
            filters: $values,
            sort: $this->given($request->query('sort')),
            direction: $request->query('dir') === 'desc' ? 'desc' : 'asc',
            page: (int) $request->query('page', 1),
            perPage: (int) $request->query('per_page', DocumentList::PAGE_SIZES[0]),
        );
        $page['rows'] = array_map(fn (array $row) => $row + ['url' => "/next/d/{$docType->name}/{$row['id']}"], $page['rows']);

        return Inertia::render('Documents/Index', [
            'docType' => ['name' => $docType->name, 'label' => $docType->displayLabel()],
            'list' => $page,
            'filters' => array_map(fn (Input $input) => $input->toArray($values) + ['value' => $values[$input->name]], $filters),
            'search' => $this->given($request->query('q')),
            'sort' => ['key' => $this->given($request->query('sort')), 'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc'],
            'pageSizes' => DocumentList::PAGE_SIZES,
            'createUrl' => app(Permissions::class)->can($user, $docType, PermissionType::Create) ? "/next/d/{$docType->name}/new" : null,
            // Still a Filament page until phase 4; administrators only.
            'customizeUrl' => $user->is_admin ? CustomizeForm::getUrl(['doctype' => $docType->name], isAbsolute: false) : null,
        ]);
    }

    /** Search a filter that picks a record (e.g. the customer); only the list's own link filters answer. */
    public function options(Request $request, string $subdomain, string $doctype, string $field): JsonResponse
    {
        [$docType, $user] = $this->open($request, $doctype);
        $input = collect((new DocumentList($docType, $user))->filters())->first(fn (Input $input) => $input->name === $field && $input->link !== null);
        abort_unless($input, 404);

        return response()->json(collect(app(LinkOptions::class)->search($input->link, (string) $request->query('q')))
            ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values());
    }

    /** @return array{0: DocType, 1: User} */
    private function open(Request $request, string $name): array
    {
        $docType = DocType::query()->with('fields')->where('name', $name)->where('is_child', false)->first();
        abort_unless($docType, 404);
        /** @var User $user */
        $user = $request->user();
        try {
            app(Permissions::class)->authorize($user, $docType, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage()); // says which permission is missing (spec §4.10)
        }

        return [$docType, $user];
    }

    private function given(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

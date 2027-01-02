<?php

namespace App\Http\Controllers\Next;

use App\Documents\DocumentList;
use App\Forms\Input;
use App\Frontend\ReactUrl;
use App\Models\DocType;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Reports\ReportExporter;
use App\Selling\DesignedList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A document list in its own design (App\Selling\DesignedList). Everything is in the address, as on every list. */
abstract class DesignedListController
{
    /** Its doc type. */
    protected const DOC_TYPE = '';

    /** The React page that shows it. */
    protected const PAGE = '';

    /** @var class-string<DesignedList> */
    protected const LIST = DesignedList::class;

    public function index(Request $request): Response
    {
        [$docType, $user, $list] = $this->open($request);
        $inputs = $list->filters($request->query());
        $values = $this->values($request, $inputs);

        return Inertia::render(static::PAGE, [
            'docType' => ['name' => $docType->name, 'label' => $docType->displayLabel()],
            'tab' => $this->tab($request),
            'list' => $list->page($this->tab($request), $this->given($request, 'q'), $values, $this->given($request, 'sort'), $this->direction($request),
                (int) $request->query('page', 1), (int) $request->query('per_page', DocumentList::PAGE_SIZES[0])),
            'filters' => array_map(fn (Input $input) => $input->toArray($values) + ['value' => $values[$input->name]], $inputs),
            'search' => $this->given($request, 'q'),
            'sort' => ['key' => $this->given($request, 'sort'), 'dir' => $this->direction($request)],
            'pageSizes' => DocumentList::PAGE_SIZES,
            'choices' => $list->choices(),
            'createUrl' => app(Permissions::class)->can($user, $docType, PermissionType::Create) ? "/next/d/{$docType->name}/new" : null,
            'customizeUrl' => $user->is_admin ? ReactUrl::to('customize-form/'.$docType->name, absolute: false) : null,
        ]);
    }

    /** "Export to Excel": everything found, as the reports export it. */
    public function export(Request $request): StreamedResponse
    {
        [, , $list] = $this->open($request);
        $values = $this->values($request, $list->filters($request->query()));
        $csv = app(ReportExporter::class)->csv($list->export($this->tab($request), $this->given($request, 'q'), $values, $this->given($request, 'sort'), $this->direction($request)));

        return response()->streamDownload(fn () => print ($csv), str_replace('_', '-', static::DOC_TYPE).'s-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** "Choose columns", for this user only; without any given, the standard ones again. */
    public function columns(Request $request): RedirectResponse
    {
        [, , $list] = $this->open($request);
        $columns = $request->input('columns');
        $list->choose(is_array($columns) ? array_values(array_filter($columns, 'is_string')) : null);

        return back();
    }

    /** @return array{0: DocType, 1: User, 2: DesignedList} */
    private function open(Request $request): array
    {
        $docType = DocType::query()->with('fields')->where('name', static::DOC_TYPE)->firstOrFail();
        /** @var User $user */
        $user = $request->user();
        try {
            app(Permissions::class)->authorize($user, $docType, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }

        $list = static::LIST;

        return [$docType, $user, new $list($docType, $user)];
    }

    /** @param  list<Input>  $inputs */
    private function values(Request $request, array $inputs): array
    {
        return collect($inputs)->mapWithKeys(fn (Input $input) => [$input->name => $this->given($request, $input->name)])->all();
    }

    private function tab(Request $request): string
    {
        return in_array($tab = $request->query('tab'), (static::LIST)::TABS, true) ? $tab : 'all';
    }

    private function direction(Request $request): string
    {
        return $request->query('dir') === 'desc' ? 'desc' : 'asc';
    }

    private function given(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}

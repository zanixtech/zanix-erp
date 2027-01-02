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
use App\Selling\SalesInvoiceList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The sales invoice list in its own design (Aga, 2027-01-02). Everything is in the address, as on every list. */
final class SalesInvoiceListController
{
    public function index(Request $request): Response
    {
        [$docType, $user, $list] = $this->open($request);
        $inputs = $list->filters($request->query());
        $values = $this->values($request, $inputs);

        return Inertia::render('Documents/SalesInvoices', [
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

        return response()->streamDownload(fn () => print ($csv), 'sales-invoices-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** "Choose columns", for this user only; without any given, the standard ones again. */
    public function columns(Request $request): RedirectResponse
    {
        [, , $list] = $this->open($request);
        $columns = $request->input('columns');
        $list->choose(is_array($columns) ? array_values(array_filter($columns, 'is_string')) : null);

        return back();
    }

    /** @return array{0: DocType, 1: User, 2: SalesInvoiceList} */
    private function open(Request $request): array
    {
        $docType = DocType::query()->with('fields')->where('name', 'sales_invoice')->firstOrFail();
        /** @var User $user */
        $user = $request->user();
        try {
            app(Permissions::class)->authorize($user, $docType, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }

        return [$docType, $user, new SalesInvoiceList($docType, $user)];
    }

    /** @param  list<Input>  $inputs */
    private function values(Request $request, array $inputs): array
    {
        return collect($inputs)->mapWithKeys(fn (Input $input) => [$input->name => $this->given($request, $input->name)])->all();
    }

    private function tab(Request $request): string
    {
        return in_array($tab = $request->query('tab'), SalesInvoiceList::TABS, true) ? $tab : 'all';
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

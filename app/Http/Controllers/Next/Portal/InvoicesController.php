<?php

namespace App\Http\Controllers\Next\Portal;

use App\Frontend\Paged;
use App\Models\Document;
use App\Models\PortalUser;
use App\Portal\PortalInvoices;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** A customer's invoices on the portal (spec §6.3): what they bought, what they owe, and the PDF. */
final class InvoicesController
{
    public function index(Request $request, string $subdomain, PortalInvoices $invoices): Response
    {
        /** @var PortalUser $person */
        $person = Auth::guard('portal')->user();
        $search = trim((string) $request->query('search', ''));
        $owed = (string) $request->query('owed', '');

        $page = $invoices->query($person)->select('sales_invoices.*')
            ->when($search !== '', fn ($q) => $q->where('sales_invoices.name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->when($owed === 'yes', fn ($q) => $q->where('outstanding_amount', '>', 0))
            ->when($owed === 'no', fn ($q) => $q->where('outstanding_amount', '<=', 0))
            ->orderByDesc('posting_date')->orderByDesc('sales_invoices.id')
            ->paginate(25)->withQueryString();

        return Inertia::render('Portal/Invoices', [
            'customer' => $person->customerName(),
            'summary' => $invoices->summary($person),
            'search' => $search,
            'owed' => in_array($owed, ['yes', 'no'], true) ? $owed : '',
            'invoices' => Paged::of($page, fn (Document $r) => [
                'id' => $r->getKey(),
                'name' => $r->name,
                'date' => $r->posting_date ? Carbon::parse($r->posting_date)->format('Y-m-d') : null,
                'due' => $r->due_date ? Carbon::parse($r->due_date)->format('Y-m-d') : null,
                'company' => $invoices->company($r),
                'total' => $invoices->money($r, (string) $r->grand_total),
                'owed' => $invoices->money($r, (string) $r->outstanding_amount),
                'status' => $r->status ? __($r->status) : null,
                'tone' => match ($r->status) {
                    'Paid' => 'green', default => 'gray'
                },
                'pdfUrl' => route('zanix.portal.invoice', ['subdomain' => $subdomain, 'id' => $r->getKey()]),
            ]),
        ]);
    }
}

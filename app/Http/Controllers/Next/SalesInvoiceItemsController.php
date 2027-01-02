<?php

namespace App\Http\Controllers\Next;

use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\SalesInvoiceScreen;
use App\Support\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Items for the search box of a sales invoice and of a return without a receipt, by name, code or barcode (App\Selling\SalesInvoiceScreen::find). */
final class SalesInvoiceItemsController
{
    public function __invoke(Request $request, SalesInvoiceScreen $screen, Permissions $permissions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $docType = DocType::named($request->routeIs('zanix.next.sales-return.*') ? 'sales_return' : 'sales_invoice');
        abort_unless($permissions->can($user, $docType, PermissionType::Create) || $permissions->can($user, $docType, PermissionType::Write), 403);

        return response()->json($screen->find((string) Digits::normalize((string) $request->query('q')), array_filter((array) $request->query('values', []), 'is_scalar'), $user));
    }
}

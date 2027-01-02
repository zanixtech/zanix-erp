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

/** Items for the search box of a sales invoice, a quotation, a sales order, a delivery note and a return without a receipt, by name, code or barcode (App\Selling\SalesInvoiceScreen::find). */
final class SalesInvoiceItemsController
{
    public function __invoke(Request $request, SalesInvoiceScreen $screen, Permissions $permissions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $name = str_replace('-', '_', explode('.', (string) $request->route()->getName())[2]);
        $docType = DocType::named($name);
        abort_unless($permissions->can($user, $docType, PermissionType::Create) || $permissions->can($user, $docType, PermissionType::Write), 403);

        return response()->json($screen->find((string) Digits::normalize((string) $request->query('q')), array_filter((array) $request->query('values', []), 'is_scalar'), $user, everywhere: $name === 'quotation'));
    }
}

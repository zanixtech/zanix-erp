<?php

namespace App\Http\Controllers\Next;

use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\SalesReturnScreen;
use App\Support\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Invoices for the sales return's "Find the invoice" box (App\Selling\SalesReturnScreen::findInvoices). */
final class SalesReturnInvoicesController
{
    public function __invoke(Request $request, SalesReturnScreen $screen, Permissions $permissions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $docType = DocType::named('sales_return');
        abort_unless($permissions->can($user, $docType, PermissionType::Create) || $permissions->can($user, $docType, PermissionType::Write), 403);

        return response()->json($screen->findInvoices((string) Digits::normalize((string) $request->query('q')), $user));
    }
}

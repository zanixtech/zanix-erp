<?php

namespace App\Http\Controllers\Next;

use App\Models\DocType;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Selling\DeliveryNoteScreen;
use App\Support\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Orders for the delivery note's "Find the order" box, and what is left to deliver of the one chosen (App\Selling\DeliveryNoteScreen). */
final class DeliveryNoteOrdersController
{
    public function __construct(private readonly DeliveryNoteScreen $screen, private readonly Permissions $permissions) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->screen->findOrders((string) Digits::normalize((string) $request->query('q')), $this->user($request)));
    }

    public function show(Request $request, string $subdomain, int $order): JsonResponse
    {
        $answer = $this->screen->start($order, $this->user($request));
        abort_if($answer === null, 404);

        return response()->json($answer);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        $docType = DocType::named('delivery_note');
        abort_unless($this->permissions->can($user, $docType, PermissionType::Create) || $this->permissions->can($user, $docType, PermissionType::Write), 403);

        return $user;
    }
}

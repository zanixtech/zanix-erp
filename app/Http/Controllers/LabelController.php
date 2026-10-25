<?php

namespace App\Http\Controllers;

use App\Inventory\Labels;
use App\Models\DocType;
use App\Models\Language;
use App\Models\User;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** /labels?items=12:5,13:2&size=roll-50x25&lang=ar — barcode labels as a PDF (spec §6.2). */
class LabelController
{
    public function __invoke(Request $request, Labels $labels, Permissions $permissions): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($permissions->can($user, DocType::named('item'), PermissionType::Read), 403);

        $lines = [];
        foreach (explode(',', (string) $request->query('items')) as $pair) {
            [$id, $count] = array_pad(explode(':', $pair), 2, '1');
            if (ctype_digit($id) && ctype_digit($count) && (int) $count > 0) {
                $lines[] = [(int) $id, min((int) $count, Labels::MAX)];
            }
        }
        abort_if($lines === [], 404);

        $size = array_key_exists($request->query('size'), Labels::SIZES) ? $request->query('size') : 'roll-50x25';
        $locale = Language::isEnabled($request->query('lang')) ? $request->query('lang') : app()->getLocale();

        return response($labels->pdf($lines, $size, $locale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="labels.pdf"',
        ]);
    }
}

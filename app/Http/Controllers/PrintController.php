<?php

namespace App\Http\Controllers;

use App\Models\DocType;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Permissions\PermissionDenied;
use App\Permissions\Permissions;
use App\Permissions\PermissionType;
use App\Printing\Exceptions\TemplateError;
use App\Printing\PrintRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * /print/{doctype}/{id}?format=&lang=&pdf=1 (spec §4.6): any document, any
 * enabled language, standard or the company's own format; printing is
 * recorded in the document's activity log.
 */
class PrintController
{
    public function __invoke(Request $request, string $subdomain, string $doctype, int $id, PrintRenderer $renderer, Permissions $permissions): Response
    {
        /** @var User $user */
        $user = $request->user();
        $docType = DocType::query()->with('fields')->where('name', $doctype)->where('is_child', false)->firstOrFail();

        try {
            $permissions->authorize($user, $docType, PermissionType::Read);
        } catch (PermissionDenied $e) {
            abort(403, $e->getMessage());
        }
        abort_unless($permissions->canSee($user, $docType, $id), 404);

        $document = Document::for($docType)->newQuery()->findOrFail($id);
        $format = $this->format($docType, $request->query('format'));
        $locale = Language::isEnabled($request->query('lang')) ? $request->query('lang') : app()->getLocale();
        $alsoIn = preg_match('/^[A-Z]{3}$/', (string) $request->query('also')) ? $request->query('also') : null; // total also in this currency
        $withImages = $request->has('images') ? $request->boolean('images') : null; // print dialog's override for item images

        try {
            if ($request->boolean('pdf')) {
                $pdf = $renderer->pdf($document, $format, $locale, $alsoIn, $withImages);
                $renderer->logPrinted($document, $format, $locale, $user);

                return response($pdf, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="'.Str::slug($docType->displayLabel().' '.$document->title()).'.pdf"',
                ]);
            }

            $html = $renderer->html($document, $format, $locale, alsoIn: $alsoIn, withImages: $withImages);
            $renderer->logPrinted($document, $format, $locale, $user);
        } catch (TemplateError $e) {
            return response()->view('errors.print-format', ['message' => $e->getMessage()], 422);
        }

        // A print button for the browser view; hidden when printing.
        $button = '<div class="zx-print-actions"><button onclick="window.print()" style="padding:8px 16px;background:#C8102E;color:#fff;border:0;border-radius:6px;font:inherit;cursor:pointer">'.e(__('Print')).'</button></div>';

        return response(str_replace('<body>', '<body>'.$button, $html));
    }

    private function format(DocType $docType, ?string $requested): ?PrintFormat
    {
        $formats = PrintFormat::query()->where('doc_type_id', $docType->id);

        if ($requested === 'standard') {
            return null;
        }

        if (is_numeric($requested)) {
            return (clone $formats)->findOrFail((int) $requested);
        }

        return $formats->where('is_default', true)->first();
    }
}

<?php

namespace App\Printing;

use App\Audit\Activity;
use App\Audit\AuditTrail;
use App\I18n\NumberWords;
use App\Models\Currency;
use App\Models\Document;
use App\Models\Language;
use App\Models\PrintFormat;
use App\Models\User;
use App\Printing\Exceptions\TemplateError;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFunction;

/**
 * Prints any document in any enabled language (spec §4.6), as HTML for the
 * browser or as a PDF. Customers' templates run in Twig's sandbox: only
 * the tags, filters and functions below, no access to objects or code.
 */
class PrintRenderer
{
    public const ALLOWED_TAGS = ['if', 'for', 'set', 'apply'];

    public const ALLOWED_FILTERS = ['escape', 'e', 'upper', 'lower', 'title', 'capitalize', 'default', 'length', 'join', 'nl2br', 'date', 'number_format', 'first', 'last', 'slice', 'trim', 'replace', 'format', 'abs', 'round', 'keys', 'batch', 'striptags'];

    public const ALLOWED_FUNCTIONS = ['label', 'words', 'attribute', 'range', 'cycle'];

    public function __construct(private readonly PrintContext $context, private readonly AuditTrail $audit) {}

    /** HTML of the document in the given language. The screen language is restored afterwards. */
    public function html(Document $document, ?PrintFormat $format, string $locale, bool $forPdf = false, ?string $alsoIn = null, ?bool $withImages = null): string
    {
        return $this->inLocale($locale, function () use ($document, $format, $locale, $forPdf, $alsoIn, $withImages) {
            $context = $this->context->build($document, $locale, $alsoIn, $withImages);
            $body = $format
                ? $this->renderSandboxed($format->template, $context, $format->name)
                : view($context['print']['layout'] === 'trade' ? 'print.trade' : 'print.standard', $context)->render();

            return view('print.page', [
                'body' => $body,
                'css' => $format?->css,
                'context' => $context,
                'paper' => $format?->paper ?? 'A4',
                'forPdf' => $forPdf,
            ])->render();
        });
    }

    /** A PDF of the document (for downloading, WhatsApp, email). */
    public function pdf(Document $document, ?PrintFormat $format, string $locale, ?string $alsoIn = null, ?bool $withImages = null): string
    {
        $html = $this->html($document, $format, $locale, forPdf: true, alsoIn: $alsoIn, withImages: $withImages);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $this->paper($format),
            'orientation' => $format?->orientation ?? 'P',
            'tempDir' => storage_path('app/mpdf'),
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'default_font' => 'dejavusans',
            'margin_top' => 12, 'margin_bottom' => 12, 'margin_left' => 12, 'margin_right' => 12,
        ], app(PdfAssets::class)->container());
        $mpdf->SetDirectionality(Language::directionOf($locale));
        $mpdf->SetTitle($document->title());

        // Big data: URIs are slow and memory-heavy for the PDF engine. Write each image once
        // to a temp file and rewrite the HTML to reference it.
        $tempFiles = []; // data: URI => file, for this PDF only (deleted when it's done)
        $toFile = function (string $uri) use (&$tempFiles): string {
            if (isset($tempFiles[$uri])) {
                return $tempFiles[$uri];
            }
            [$meta, $data] = explode(',', $uri, 2) + [1 => ''];
            $ext = str_contains($meta, 'png') ? 'png' : (str_contains($meta, 'jpeg') ? 'jpg' : (str_contains($meta, 'webp') ? 'webp' : 'img'));
            $path = storage_path('app/mpdf/'.uniqid('zxprint-', true).'.'.$ext);
            file_put_contents($path, base64_decode($data));

            return $tempFiles[$uri] = $path;
        };
        // On a regex failure (e.g. a huge image over the backtrack limit) keep the HTML as it was.
        $html = preg_replace_callback('#data:image/[a-z+]+;base64,[A-Za-z0-9+/=]+#', fn ($m) => $toFile($m[0]), $html) ?? $html;

        // The PDF engine's own watermark, from <zx-watermark src="..."> if the template asks for one.
        // Like every image, it must be in the tenant's print-assets folder or a data: URI (PdfAssets).
        $html = preg_replace_callback('#<zx-watermark\s+src="([^"]+)"\s*/?>(?:</zx-watermark>)?#i', function ($m) use ($mpdf) {
            // 150 × 150 mm, centred on the page, under the content.
            $mpdf->SetWatermarkImage($m[1], 0.1, [150, 150], [30, 70]);
            $mpdf->watermarkImgBehind = true;
            $mpdf->showWatermarkImage = true;

            return '';
        }, $html) ?? $html;
        // The engine reads the watermark while it finishes each page, up to Output: keep the files until then.
        try {
            $mpdf->WriteHTML($html);

            return $mpdf->Output('', 'S');
        } finally {
            foreach ($tempFiles as $path) {
                @unlink($path);
            }
        }
    }

    /** Writes "printed" to the document's activity log (spec §4.5). */
    public function logPrinted(Document $document, ?PrintFormat $format, string $locale, ?User $user): void
    {
        $this->audit->record($document, Activity::Printed, $user, [
            'format' => $format?->name ?? __('Standard'),
            'language' => Language::query()->find($locale)?->native_name ?? $locale,
        ]);
    }

    /** Checks a template before it's saved; throws with the line and the reason. */
    public function validateTemplate(string $template, string $name = 'template'): void
    {
        try {
            // Compiling finds syntax errors; the sandbox checks tags, filters and functions when
            // the template runs, so run it once with empty values.
            $this->twig($template)->render('template', ['doc' => [], 'raw' => [], 'labels' => [], 'layout' => [], 'company' => [], 'print' => []]);
        } catch (TwigError $e) {
            throw new TemplateError($this->explain($e, $name));
        }
    }

    /** @param array<string, mixed> $context */
    private function renderSandboxed(string $template, array $context, string $name): string
    {
        try {
            return $this->twig($template)->render('template', $context);
        } catch (TwigError $e) {
            throw new TemplateError($this->explain($e, $name));
        }
    }

    private function twig(string $template): Environment
    {
        $twig = new Environment(new ArrayLoader(['template' => $template]), [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
        ]);

        $twig->addFunction(new TwigFunction('label', fn (array $context, string $field) => $context['labels'][$field] ?? $field, ['needs_context' => true]));
        // {{ words(raw.grand_total) }} or {{ words(raw.paid_amount, 'USD') }}: the amount in words in the print language.
        $twig->addFunction(new TwigFunction('words', function (array $context, mixed $amount, ?string $currency = null) {
            $code = $currency ?? ($context['company']['currency'] ?? null);

            return app(NumberWords::class)->spell((string) ($amount ?? '0'), $context['print']['language'] ?? 'en', $code ? Currency::query()->where('code', $code)->first() : null) ?? '';
        }, ['needs_context' => true]));
        $twig->addExtension(new SandboxExtension(new SecurityPolicy(self::ALLOWED_TAGS, self::ALLOWED_FILTERS, [], [], self::ALLOWED_FUNCTIONS), true));

        return $twig;
    }

    private function explain(TwigError $e, string $name): string
    {
        $reason = $e->getRawMessage();

        if ($e instanceof SecurityError) {
            $reason = __('this is not allowed in print formats (:detail). Allowed tags: :tags; filters: :filters; functions: :functions.', [
                'detail' => $e->getRawMessage(),
                'tags' => implode(', ', self::ALLOWED_TAGS),
                'filters' => implode(', ', self::ALLOWED_FILTERS),
                'functions' => implode(', ', self::ALLOWED_FUNCTIONS),
            ]);
        }

        return __('Print format ":name", line :line: :reason', ['name' => $name, 'line' => $e->getTemplateLine() ?: '?', 'reason' => $reason]);
    }

    private function inLocale(string $locale, callable $callback): mixed
    {
        $screen = app()->getLocale();
        app()->setLocale($locale);
        Carbon::setLocale($locale);

        try {
            return $callback();
        } finally {
            app()->setLocale($screen);
            Carbon::setLocale($screen);
        }
    }

    private function paper(?PrintFormat $format): string|array
    {
        return match ($format?->paper) {
            'A5' => 'A5', 'Letter' => 'Letter', '80mm' => [80, 297],
            default => 'A4',
        };
    }
}

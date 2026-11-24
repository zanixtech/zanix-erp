<?php

namespace App\Printing;

use Mpdf\Container\ContainerInterface;
use Mpdf\Container\SimpleContainer;
use Mpdf\File\LocalContentLoaderInterface;
use Mpdf\Http\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * What a print format may load into a PDF: images (img, CSS url(), the watermark) from the
 * tenant's own print-assets folder, or embedded as data: URIs. Nothing else on the server's
 * disk, and nothing from the network, so a template can't read another file or call a URL.
 */
class PdfAssets implements ClientInterface, LocalContentLoaderInterface
{
    /** @var list<string> */
    private array $folders;

    public function __construct()
    {
        // Resolved when a file is checked: the engine creates its temp folder after this.
        $this->folders = [
            storage_path('app/print-assets'), // images a print format uses (per tenant)
            storage_path('app/mpdf'),         // data: URIs written out for this PDF
            base_path('vendor/mpdf/mpdf/data'), // the engine's own files
        ];
    }

    public function load($path)
    {
        return $this->allowed((string) $path) ? file_get_contents($path) : null;
    }

    public function sendRequest(RequestInterface $request)
    {
        // The engine logs this and leaves the image out.
        throw new \InvalidArgumentException('Print formats cannot load files from the network: '.$request->getUri());
    }

    public function allowed(string $path): bool
    {
        $real = realpath(preg_replace('#^file://#', '', $path) ?? $path);
        if ($real === false || ! is_file($real)) {
            return false;
        }
        foreach ($this->folders as $folder) {
            $root = realpath($folder);
            if ($root !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /** For mPDF's constructor: these replace its file loader and HTTP client. */
    public function container(): ContainerInterface
    {
        return new SimpleContainer(['localContentLoader' => $this, 'httpClient' => $this]);
    }
}

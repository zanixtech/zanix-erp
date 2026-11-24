<?php

namespace Tests\Feature\Printing;

use App\Models\DocType;
use App\Models\PrintFormat;
use App\Printing\PdfAssets;
use App\Printing\PrintRenderer;
use Illuminate\Support\Facades\Storage;
use Mpdf\PsrHttpMessageShim\Request;
use Tests\Feature\Accounting\AccountingTestCase;

class CustomFormatTest extends AccountingTestCase
{
    public function test_custom_templates_can_use_an_image_from_the_print_assets_folder_and_mark_a_watermark(): void
    {
        Storage::fake('local');
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEUAAACnej3aAAAAAXRSTlMAQObYZgAAAAtJREFUCNdjYAAAAAIAAeIhvDMAAAAASUVORK5CYII=');
        $dir = storage_path('app/print-assets');
        is_dir($dir) || mkdir($dir, 0755, true);
        $path = $dir.'/water.png';
        file_put_contents($path, $image);

        $format = PrintFormat::query()->create([
            'doc_type_id' => DocType::named('journal_entry')->id, 'name' => 'Custom', 'paper' => 'A4', 'orientation' => 'P',
            'template' => '<zx-watermark src="'.$path.'"><h1>{{ doc.name }}</h1><img src="'.$path.'" alt="">',
        ]);

        $entry = $this->journal([['1110', '100', '0'], ['3900', '0', '100']]);
        $html = app(PrintRenderer::class)->html($entry, $format, 'en');
        $this->assertStringContainsString('<zx-watermark', $html, 'The marker stays in the HTML; only the PDF path strips it');

        $pdf = app(PrintRenderer::class)->pdf($entry, $format, 'en');
        $this->assertSame('%PDF', substr($pdf, 0, 4));
        $this->assertGreaterThan(300, strlen($pdf));
    }

    public function test_a_template_cannot_load_other_files_on_the_server_or_anything_from_the_network(): void
    {
        $dir = storage_path('app/print-assets');
        is_dir($dir) || mkdir($dir, 0755, true);
        file_put_contents($dir.'/logo.png', 'x');
        $assets = app(PdfAssets::class);

        $this->assertTrue($assets->allowed($dir.'/logo.png'));
        $this->assertTrue($assets->allowed('file://'.$dir.'/logo.png'));
        $this->assertFalse($assets->allowed(base_path('.env.example')), 'Outside the print-assets folder');
        $this->assertFalse($assets->allowed($dir.'/../../../.env.example'), 'No climbing out with ../');
        $this->assertFalse($assets->allowed($dir), 'Not a folder');
        $this->assertNull($assets->load(base_path('composer.json')));
        $this->assertSame('x', $assets->load($dir.'/logo.png'));
        $this->expectException(\InvalidArgumentException::class);
        $assets->sendRequest(new Request('GET', 'http://169.254.169.254/latest/meta-data/'));
    }

    public function test_an_embedded_watermark_still_prints_and_leaves_no_files_behind(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEUAAACnej3aAAAAAXRSTlMAQObYZgAAAAtJREFUCNdjYAAAAAIAAeIhvDMAAAAASUVORK5CYII=';
        $format = PrintFormat::query()->create([
            'doc_type_id' => DocType::named('journal_entry')->id, 'name' => 'Embedded', 'paper' => 'A4', 'orientation' => 'P',
            'template' => '<zx-watermark src="'.$png.'"><h1>{{ doc.name }}</h1><img src="'.$png.'" alt="">',
        ]);
        $before = glob(storage_path('app/mpdf/zxprint-*')) ?: [];

        $entry = $this->journal([['1110', '100', '0'], ['3900', '0', '100']]);
        $pdf = app(PrintRenderer::class)->pdf($entry, $format, 'en');
        $again = app(PrintRenderer::class)->pdf($entry, $format, 'en'); // a second PDF in the same process (a queue worker)

        $this->assertSame(['%PDF', '%PDF'], [substr($pdf, 0, 4), substr($again, 0, 4)], 'The watermark file is still there when the page is finished');
        $this->assertSame($before, glob(storage_path('app/mpdf/zxprint-*')) ?: [], 'and removed afterwards');
    }
}

<?php

namespace Tests\Feature\Printing;

use App\Models\DocType;
use App\Models\PrintFormat;
use App\Printing\PrintRenderer;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Accounting\AccountingTestCase;

class CustomFormatTest extends AccountingTestCase
{
    public function test_custom_templates_can_use_an_image_file_on_disk_and_mark_a_watermark(): void
    {
        Storage::fake('local');
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEUAAACnej3aAAAAAXRSTlMAQObYZgAAAAtJREFUCNdjYAAAAAIAAeIhvDMAAAAASUVORK5CYII=');
        $dir = storage_path('app');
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
}

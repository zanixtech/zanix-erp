<?php

namespace Tests\Feature\Pos;

use App\Filament\App\Pages\PosPage;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Support\Code128;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class PosScreenTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    public function test_the_login_page_still_renders_with_the_till_configured(): void
    {
        auth('web')->logout();
        $this->get(self::HOST.'/login')->assertOk();
    }

    public function test_the_till_opens_a_shift_then_loads_its_script_and_settings(): void
    {
        $profile = app(DocumentService::class)->create(DocType::named('pos_profile'), ['profile_name' => 'Till 1', 'company_id' => $this->company->id,
            'warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id'),
            'cash_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')], $this->admin);

        $this->get(self::HOST.'/pos')->assertOk()->assertSee('Open shift');

        Livewire::test(PosPage::class)->set('profileId', $profile->id)->set('openingCash', '25000')->call('openShift')->assertRedirect();
        $shift = DB::table('pos_shifts')->where('cashier_id', $this->admin->id)->first();
        $this->assertSame('25000.000', (string) DB::table('pos_shift_counts')->where('parent_id', $shift->id)->value('opening_amount'));

        $page = $this->get(self::HOST.'/pos')->assertOk()->getContent();
        $this->assertStringEndsWith('/pos-api/catalogue/'.$profile->id, (new PosPage)->config()['urls']['catalogue']);
        foreach (['zanixPos(', '/js/app/zanix-pos.js', $shift->name] as $expected) {
            $this->assertStringContainsString($expected, $page, "Missing: {$expected}");
        }
    }

    public function test_the_receipt_barcode_encodes_the_sale_number(): void
    {
        $svg = Code128::svg('ACC-SINV-2026-00001');
        $this->assertStringContainsString('aria-label="ACC-SINV-2026-00001"', $svg);
        // Start B, 19 characters and the checksum: 21 symbols of 11 modules; the stop 13; 20 modules of quiet zone.
        $this->assertStringContainsString('viewBox="0 0 '.(21 * 11 + 13 + 20).' ', $svg);
        $this->assertSame(104, Code128::values('PJJ123C')[0]);
        $this->assertSame(55, Code128::values('PJJ123C')[8], '(104 + 48·1 + 42·2 + 42·3 + 17·4 + 18·5 + 19·6 + 35·7) mod 103');
    }
}

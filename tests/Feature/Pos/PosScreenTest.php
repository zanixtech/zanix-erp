<?php

namespace Tests\Feature\Pos;

use App\Filament\App\Pages\PosPage;
use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\User;
use App\Support\Code128;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class PosScreenTest extends MetadataTestCase
{
    private const HOST = 'http://acme.zanix.test';

    public function test_the_login_page_still_renders_with_the_till_configured(): void
    {
        auth('web')->logout();
        $this->withoutVite();
        $this->get(self::HOST.'/next/login')->assertOk();
    }

    public function test_the_till_opens_a_shift_then_runs_on_the_react_screen(): void
    {
        $this->withoutVite();
        $this->get(self::HOST.'/next/pos')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Pos')
            ->where('till', null)->where('profiles', [])->where('newProfileUrl', '/next/d/pos_profile/new')->etc());

        $profile = app(DocumentService::class)->create(DocType::named('pos_profile'), ['profile_name' => 'Till 1', 'company_id' => $this->company->id,
            'warehouse_id' => DB::table('warehouses')->where('warehouse_name', 'like', 'Main Store%')->value('id'),
            'cash_method_id' => DB::table('payment_methods')->where('method_name', 'Cash')->value('id')], $this->admin);

        $this->get(self::HOST.'/pos')->assertRedirect('/next/pos');
        $this->get(self::HOST.'/next/pos')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('till', null)->where('profiles', [['value' => (string) $profile->id, 'label' => 'Till 1']])->where('newProfileUrl', null)->etc());

        $this->post(self::HOST.'/next/pos', ['pos_profile_id' => $profile->id, 'opening_cash' => 'x'])->assertSessionHasErrors('opening_cash');
        $this->post(self::HOST.'/next/pos', ['pos_profile_id' => 999999])->assertForbidden();
        $this->post(self::HOST.'/next/pos', ['pos_profile_id' => $profile->id, 'opening_cash' => '25000'])->assertRedirect('/next/pos');
        $shift = DB::table('pos_shifts')->where('cashier_id', $this->admin->id)->first();
        $this->assertSame('25000.000', (string) DB::table('pos_shift_counts')->where('parent_id', $shift->id)->value('opening_amount'));

        $this->get(self::HOST.'/next/pos')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('till.shift.name', $shift->name)
            ->where('till.profile.name', 'Till 1')
            ->where('till.methods.0.cash', true)
            ->where('till.urls.catalogue', fn (string $url) => str_ends_with($url, '/pos-api/catalogue/'.$profile->id))
            ->where('till.urls.shift', self::HOST.'/next/d/pos_shift/'.$shift->id)
            ->where('till.urls.sw', self::HOST.'/pos-sw.js')
            ->etc());
        $this->assertSame(self::HOST.'/next/pos', PosPage::getUrl());
    }

    public function test_the_service_worker_keeps_the_react_till_for_offline_use(): void
    {
        $js = $this->get(self::HOST.'/pos-sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/')->getContent();
        $this->assertStringContainsString("var TILL = '/next/pos';", $js);
        $this->assertStringContainsString('build|css|js|fonts', $js, 'The React build is kept too');
    }

    public function test_people_who_cannot_sell_have_no_till(): void
    {
        $this->actingAs(User::query()->create(['name' => 'Viewer', 'email' => 'viewer@acme.test', 'password' => 'secret-secret']));

        $this->get(self::HOST.'/next/pos')->assertForbidden();
        $this->post(self::HOST.'/next/pos', ['pos_profile_id' => 1])->assertForbidden();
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

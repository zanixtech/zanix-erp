<?php

namespace Tests\Feature;

use App\Metadata\DocumentService;
use App\Models\Account;
use App\Models\DocType;
use App\Models\Partner;
use App\Models\Setting;
use App\Notices\NoticeDisplay;
use App\Permissions\UserManager;
use App\Setup\SampleData;
use App\Setup\SetupWizard;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Metadata\MetadataTestCase;

class SetupWizardTest extends MetadataTestCase
{
    private const APP = 'http://acme.zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::put(SetupWizard::PENDING, true); // as after signup
    }

    public function test_a_new_customer_is_sent_to_the_wizard_until_it_is_finished(): void
    {
        $this->get(self::APP.'/next')->assertRedirect(self::APP.'/next/setup');
        $this->get(self::APP.'/setup')->assertRedirect('/next/setup');
        $this->get(self::APP.'/next/setup')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Setup')->where('pending', true)->etc());

        $this->post(self::APP.'/next/setup', ['name' => 'Acme Trading LLC', 'tax_id' => '123456789', 'currency_id' => $this->currencyId('USD'), 'stock_valuation_method' => 'Moving Average',
            'owners' => [['partner_name' => 'Rebin', 'share_percent' => 60], ['partner_name' => 'Hawre', 'share_percent' => 40]], 'sample_data' => false])
            ->assertSessionHasNoErrors()->assertRedirect('/next');

        $this->assertFalse(SetupWizard::pending());
        $this->company->refresh();
        $this->assertSame(['Acme Trading LLC', '123456789', $this->currencyId('USD'), 'Moving Average'],
            [$this->company->name, $this->company->tax_id, $this->company->default_currency_id, $this->company->stock_valuation_method]);
        $this->assertSame('Acme Trading LLC', $this->tenant->fresh()->name);
        $this->assertSame([$this->currencyId('USD')], DB::table('price_lists')->pluck('currency_id')->unique()->values()->all(), 'The empty price lists follow the currency');
        $partners = Partner::query()->orderBy('id')->get();
        $this->assertSame([['Rebin', 60.0], ['Hawre', 40.0]], $partners->map(fn ($p) => [$p->partner_name, (float) $p->share_percent])->all());
        $this->assertTrue(Account::query()->where('account_name', 'Rebin - Capital')->exists());
        $this->assertTrue(Account::query()->where('account_name', 'Hawre - Withdrawals')->exists());
        $this->assertFalse(SampleData::exists());
        $this->get(self::APP.'/next/setup')->assertForbidden(); // nothing left to do there
        $this->get(self::APP.'/next')->assertOk();
    }

    public function test_the_shares_must_add_up_to_100(): void
    {
        $this->post(self::APP.'/next/setup', ['owners' => [['partner_name' => 'Rebin', 'share_percent' => 50], ['partner_name' => 'Hawre', 'share_percent' => 30]]] + SetupWizard::defaults($this->admin))
            ->assertRedirect();
        $this->assertSame(['Setup is not finished yet.'], array_column(session(NoticeDisplay::SESSION_KEY, []), 'title'));

        $this->assertTrue(SetupWizard::pending());
        $this->assertSame(0, Partner::query()->count());

        // The owners step checks the shares before moving on.
        $this->postJson(self::APP.'/next/setup/owners', ['owners' => [['partner_name' => 'Rebin', 'share_percent' => 50]]])->assertUnprocessable()
            ->assertJsonPath('errors.owners.0', 'The owners\' shares add up to 50%. They must add up to exactly 100%; for two equal owners enter 50 and 50.');
    }

    public function test_sample_data_can_be_added_and_deleted_except_what_is_used(): void
    {
        $this->post(self::APP.'/next/setup', ['sample_data' => true] + SetupWizard::defaults($this->admin))->assertSessionHasNoErrors()->assertRedirect('/next');

        $this->assertTrue(SampleData::exists());
        $this->assertSame(9, DB::table('items')->count());
        $this->assertSame(4, DB::table('customers')->count());
        $this->get(self::APP.'/next/setup')->assertOk()->assertInertia(fn (Assert $page) => $page->where('pending', false)->etc()); // the page now offers to delete it

        $sara = DB::table('customers')->where('name', 'C-SARA')->value('id');
        $install = DB::table('items')->where('name', 'INSTALL')->value('id');
        app(DocumentService::class)->create(DocType::named('sales_invoice'), ['customer_id' => $sara, 'items' => [['item_id' => $install, 'qty' => '1', 'rate' => '25000']]], $this->admin);

        $this->delete(self::APP.'/next/setup/sample-data')->assertRedirect('/next/setup');
        $notices = session(NoticeDisplay::SESSION_KEY, []);
        $this->assertCount(1, $notices);
        $this->assertStringStartsWith('Deleted ', $notices[0]['title']);

        $this->assertSame(['C-SARA'], DB::table('customers')->pluck('name')->all(), 'The one on an invoice is kept');
        $this->assertSame(['INSTALL'], DB::table('items')->pluck('name')->all());
        $this->assertTrue(SampleData::exists(), 'Still listed, to delete once the invoice is gone');
    }

    public function test_only_administrators_see_the_wizard(): void
    {
        $clerk = app(UserManager::class)->create(['name' => 'Clerk', 'email' => 'clerk@acme.test', 'password' => 'secret-secret-1']);
        $this->actingAs($clerk);

        $this->get(self::APP.'/next/setup')->assertForbidden();
        $this->get(self::APP.'/next')->assertOk();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\TenantStatus;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metadata\MetadataTestCase;

class WebsiteTest extends MetadataTestCase
{
    private const SITE = 'http://zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        tenancy()->end();
    }

    public function test_the_home_page_shows_the_public_plans_only(): void
    {
        $this->get(self::SITE.'/')->assertOk()->assertSee('Plans are being finalised');
        Plan::query()->create(['name' => 'Business', 'monthly_price' => 49, 'yearly_price' => 490, 'max_users' => 10, 'storage_mb' => 5120, 'modules' => ['stock', 'selling', 'pos']]);
        Plan::query()->create(['name' => 'Secret', 'monthly_price' => 1, 'yearly_price' => 10, 'storage_mb' => 100, 'modules' => [], 'is_public' => false]);

        $this->get(self::SITE.'/')->assertOk()->assertSee('Business')->assertSee('$49')->assertSee('10 users')->assertSee('5 GB')->assertDontSee('Secret');
    }

    public function test_a_signup_makes_the_customers_zanix_on_its_plan_and_tells_the_team(): void
    {
        $plan = Plan::query()->create(['name' => 'Starter', 'monthly_price' => 19, 'yearly_price' => 190, 'max_users' => 3, 'storage_mb' => 1024, 'modules' => ['stock', 'selling']]);
        $owner = OwnerUser::factory()->create();

        $response = $this->post(self::SITE.'/signup', $this->form(['plan_id' => $plan->id, 'billing_cycle' => 'yearly']));

        $tenant = Tenant::query()->where('name', 'Rwanga Foods')->sole();
        $response->assertRedirect(route('signup.done', ['customer' => $tenant->id]));
        $this->assertSame([TenantStatus::Trial, 'rwanga', $plan->id, 'yearly', '07501112233'], [$tenant->status, $tenant->subdomain(), (int) $tenant->plan_id, $tenant->billing_cycle, $tenant->phone]);
        $this->assertSame(1, DB::table('notifications')->where(['notifiable_type' => $owner->getMorphClass(), 'notifiable_id' => $owner->id])->count(), 'The team hears about it');
        $this->get(self::SITE.'/signup/ready/'.$tenant->id)->assertOk()->assertSee('rwanga.'.config('zanix.domain'))->assertSee($tenant->url('login'), false);
        $this->assertSame('rebin@rwanga.example', $tenant->run(fn () => DB::table('users')->value('email')));
        $this->assertSame('iraqi_unified', $tenant->run(fn () => DB::table('companies')->value('chart_template')));
    }

    public function test_the_customer_chooses_the_chart_of_accounts(): void
    {
        $this->get(self::SITE.'/signup')->assertOk()->assertSee('Chart of accounts')->assertSee('Iraqi unified chart')->assertSee('Standard (simple)');
        $this->post(self::SITE.'/signup', $this->form(['chart' => 'made_up']))->assertSessionHasErrors('chart');

        $this->post(self::SITE.'/signup', $this->form(['chart' => 'standard']))->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Rwanga Foods')->sole();
        $this->assertSame(['standard', 'Cash'], $tenant->run(fn () => [DB::table('companies')->value('chart_template'), DB::table('accounts')->where('account_number', '1110')->value('account_name')]));
    }

    public function test_bots_and_taken_or_reserved_addresses_are_refused(): void
    {
        $this->post(self::SITE.'/signup', $this->form(['website' => 'http://spam.example']))->assertSessionHasErrors('company');
        $this->post(self::SITE.'/signup', $this->form(['started' => Crypt::encryptString((string) now()->timestamp)]))->assertSessionHasErrors('company'); // sent at once
        $this->post(self::SITE.'/signup', $this->form(['subdomain' => 'admin']))->assertSessionHasErrors('subdomain');
        $this->post(self::SITE.'/signup', $this->form(['subdomain' => 'acme']))->assertSessionHasErrors('subdomain');
        $this->post(self::SITE.'/signup', $this->form(['password_confirmation' => 'something-else-1']))->assertSessionHasErrors('password');
        $this->assertSame(0, Tenant::query()->where('name', 'Rwanga Foods')->count());
    }

    public function test_terms_and_privacy_pages_are_shown_and_signup_needs_agreement(): void
    {
        config(['zanix.company_name' => 'Zanix Technologies LLC', 'zanix.company_email' => 'info@zanixtechnologies.com']);
        $this->get(self::SITE.'/terms')->assertOk()->assertSee('Terms of Service')->assertSee('Zanix Technologies LLC')->assertSee('info@zanixtechnologies.com')->assertSee('Governing law');
        $this->get(self::SITE.'/privacy')->assertOk()->assertSee('Privacy Policy')->assertSee('info@zanixtechnologies.com')->assertSee('Your rights');
        $this->get(self::SITE.'/signup')->assertOk()->assertSee('I agree to the')->assertSee(route('terms'), false)->assertSee(route('privacy'), false);
        $this->get(self::SITE.'/')->assertSee(route('terms'), false)->assertSee(route('privacy'), false);

        $this->post(self::SITE.'/signup', $this->form(['agree' => null]))->assertSessionHasErrors(['agree' => 'Please tick the box to agree to the Terms of Service and Privacy Policy.']);
        $this->assertSame(0, Tenant::query()->where('name', 'Rwanga Foods')->count());

        $this->post(self::SITE.'/signup', $this->form())->assertRedirect();
        $tenant = Tenant::query()->where('name', 'Rwanga Foods')->sole();
        $this->assertNotNull($tenant->legal_agreed_at);
        $this->assertSame('127.0.0.1', $tenant->legal_agreed_ip);
    }

    public function test_www_redirects_to_the_apex(): void
    {
        $this->get('http://www.zanix.test/')->assertRedirect('http://zanix.test/');
        $this->get('http://www.zanix.test/signup')->assertRedirect('http://zanix.test/signup');
        $this->get('http://www.zanix.test/signup/ready/anything?x=1')->assertRedirect('http://zanix.test/signup/ready/anything?x=1');
    }

    private function form(array $override = []): array
    {
        return $override + ['company' => 'Rwanga Foods', 'subdomain' => 'rwanga', 'name' => 'Rebin Aziz', 'email' => 'rebin@rwanga.example', 'phone' => '07501112233',
            'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1', 'currency' => 'IQD', 'chart' => 'iraqi_unified', 'agree' => '1', 'website' => '',
            'started' => Crypt::encryptString((string) now()->subSeconds(30)->timestamp)];
    }
}

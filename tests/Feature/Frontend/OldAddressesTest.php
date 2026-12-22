<?php

namespace Tests\Feature\Frontend;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\OwnerUser;
use App\Models\PortalUser;
use App\Models\Setting;
use App\Models\User;
use App\Security\SecuritySettings;
use App\Setup\SetupWizard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TenantTestCase;

/**
 * The addresses of the old screens keep working from bookmarks,
 * saved shortcuts and old notifications (spec §3): each leads to its React
 * screen, query and record kept, in the ERP, the owner portal and the
 * customer portal.
 */
class OldAddressesTest extends TenantTestCase
{
    protected bool $cloneDefaultTenant = true;

    private const APP = 'http://acme.zanix.test';

    private const MAIN = 'http://zanix.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        tenancy()->initialize($this->provisionTenant('acme'));
        (new SecuritySettings(twoFactorForAdmins: false))->save();
        Setting::put(SetupWizard::PENDING, false);
    }

    /** @return array<string, string> old address => where it leads, in the ERP */
    private static function erp(): array
    {
        return [
            '/' => '/next',
            '/?tab=sales' => '/next?tab=sales',
            '/desktop' => '/next/desktop',
            '/setup' => '/next/setup',
            '/pos' => '/next/pos',
            '/pos-held-sales' => '/next/pos-held-sales',
            '/portal-users' => '/next/portal-users',
            '/help/invoices' => '/next/help/invoices',
            '/reports/trial-balance?company_id=1&from_date=2026-01-01' => '/next/reports/trial-balance?company_id=1&from_date=2026-01-01',
            '/customize-form/customer' => '/next/customize-form/customer',
            '/accounting/chart-of-accounts' => '/next/accounting/chart-of-accounts',
            '/crm/pipeline' => '/next/crm/pipeline',
            '/my-sessions' => '/next/my-sessions',
            '/device-limit' => '/next/device-limit',
            '/api-tokens' => '/next/api-tokens',
            '/api-docs' => '/next/api-docs',
            '/approval-pin' => '/next/approval-pin',
            '/telegram' => '/next/telegram',
            '/zanix-version' => '/next/zanix-version',
            '/d/customer' => '/next/d/customer',
            '/d/customer?page=2&search=Jaff' => '/next/d/customer?page=2&search=Jaff',
            '/d/customer/new?customer_name=Jaff%20Home' => '/next/d/customer/new?customer_name=Jaff%20Home',
            '/d/sales_invoice/12' => '/next/d/sales_invoice/12',
            '/settings/email' => '/next/settings/email',
            '/settings/export' => '/next/settings/export',
            '/settings/form-labels' => '/next/settings/form-labels',
            '/settings/plan-users' => '/next/settings/plan-users',
            '/settings/security' => '/next/settings/security',
            '/settings/storage' => '/next/settings/storage',
            '/settings/users' => '/next/settings/users',
            '/settings/users/create' => '/next/settings/users/create',
            '/settings/users/5/edit' => '/next/settings/users/5/edit',
            '/settings/roles/3/edit' => '/next/settings/roles/3/edit',
            '/settings/naming-series' => '/next/settings/naming-series',
            '/settings/print-formats/create' => '/next/settings/print-formats/create',
            '/settings/security-log?page=2' => '/next/settings/security-log?page=2',
            '/settings/webhooks/7/edit' => '/next/settings/webhooks/7/edit',
        ];
    }

    /** @return array<string, string> old address => where it leads, in the owner portal */
    private static function owner(): array
    {
        return [
            '/owner' => '/next/owner',
            '/owner/customers' => '/next/owner/customers',
            '/owner/customers?search=acme' => '/next/owner/customers?search=acme',
            '/owner/plans' => '/next/owner/plans',
            '/owner/plans/create' => '/next/owner/plans/create',
            '/owner/plans/2/edit' => '/next/owner/plans/2/edit',
            '/owner/payments' => '/next/owner/payments',
            '/owner/backups' => '/next/owner/backups',
            '/owner/releases' => '/next/owner/releases',
            '/owner/releases/4/edit' => '/next/owner/releases/4/edit',
            '/owner/staff' => '/next/owner/staff',
            '/owner/staff/create' => '/next/owner/staff/create',
            '/owner/staff/6/edit' => '/next/owner/staff/6/edit',
            '/owner/demo' => '/next/owner/demo',
            '/owner/learning-hub' => '/next/owner/learning-hub',
            '/owner/translations' => '/next/owner/translations',
            '/owner/number-words' => '/next/owner/number-words',
        ];
    }

    public function test_the_erp_addresses_lead_to_the_react_screens(): void
    {
        $this->actingAs(User::query()->firstOrFail());

        foreach (self::erp() as $old => $new) {
            $this->get(self::APP.$old)->assertRedirect(self::APP.$new);
        }
    }

    public function test_the_owner_portal_addresses_lead_to_the_react_screens(): void
    {
        $owner = OwnerUser::factory()->create();
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner->fresh(), 'owner');

        foreach (self::owner() as $old => $new) {
            $this->get(self::MAIN.$old)->assertRedirect(self::MAIN.$new);
        }
    }

    public function test_the_customer_portal_addresses_lead_to_the_react_screen(): void
    {
        $admin = User::query()->firstOrFail();
        $customer = app(DocumentService::class)->create(DocType::named('customer'), ['name' => 'C-JAFF', 'phone' => self::uniquePhone(), 'customer_name' => 'Jaff Home',
            'customer_group_id' => DB::table('customer_groups')->where('customer_group_name', 'Commercial')->value('id')], $admin);
        $rebwar = PortalUser::query()->create(['customer_id' => $customer->id, 'name' => 'Rebwar', 'email' => 'rebwar@jaffhome.example', 'is_active' => true]);
        $this->actingAs($rebwar, 'portal');

        $this->get(self::APP.'/portal')->assertRedirect(self::APP.'/next/portal');
        $this->get(self::APP.'/portal/my-invoices')->assertRedirect(self::APP.'/next/portal');
        $this->get(self::APP.'/portal/login')->assertRedirect(self::APP.'/next/portal/login');
    }

    public function test_other_addresses_are_not_taken_over(): void
    {
        $this->actingAs(User::query()->firstOrFail());

        $this->get(self::APP.'/d/company/abc')->assertNotFound();
        $this->get(self::APP.'/no-such-screen')->assertNotFound();
        $this->get(self::MAIN.'/owner/no-such-screen')->assertNotFound();
        $this->get(self::MAIN.'/desktop')->assertNotFound();
        $this->assertSame('zanix.next.desktop', app('router')->getRoutes()->match(Request::create(self::APP.'/next/desktop'))->getName());
    }
}

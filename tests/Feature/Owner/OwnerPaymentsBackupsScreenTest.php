<?php

namespace Tests\Feature\Owner;

use App\Billing\Backups;
use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Backups\BackupResource;
use App\Filament\Owner\Resources\Payments\PaymentResource;
use App\Models\OwnerUser;
use App\Models\SubscriptionPayment;
use App\Models\TenantBackup;
use App\Notices\NoticeDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

/** Owner portal → Payments (spec §8.4) and Backups (spec §8.2–8.3) on React. */
class OwnerPaymentsBackupsScreenTest extends MetadataTestCase
{
    private const PAYMENTS = 'http://zanix.test/next/owner/payments';

    private const BACKUPS = 'http://zanix.test/next/owner/backups';

    /** @var list<string> backup files this test wrote, removed afterwards */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant->forceFill(['status' => TenantStatus::ReadOnly, 'paid_until' => null, 'trial_ends_at' => now()->subDay()])->save();
        tenancy()->end();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            Backups::disk()->delete($path);
        }
        parent::tearDown();
    }

    public function test_the_payment_list_is_searched_and_filtered_by_voided(): void
    {
        $this->signIn(OwnerRole::Finance);
        $payments = app(Payments::class);
        $old = $payments->record($this->tenant, '49', 1, 'cash', now()->subMonth()->toDateString(), 'R-001', null, 'Finance');
        $new = $payments->record($this->tenant, '480', 12, 'cash', now()->toDateString(), null, null, 'Finance');
        $payments->void($new, 'Entered twice', 'Finance');
        SubscriptionPayment::query()->create(['tenant_id' => 'other', 'tenant_name' => 'Beta Trading', 'amount' => '1250', 'gateway' => 'cash', 'months' => 1,
            'covers_from' => '2026-01-01', 'covers_until' => '2026-01-31', 'received_on' => now()->subMonths(2)->toDateString(), 'recorded_by' => 'Owner']);

        $this->get(self::PAYMENTS)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Payments')
            ->where('url', '/next/owner/payments')
            ->where('search', '')->where('voided', '')
            ->where('payments.total', 3)
            ->where('payments.rows.0.id', $new->id)
            ->where('payments.rows.0.amount', '$480.00')
            ->where('payments.rows.0.paidBy', 'Cash')
            ->where('payments.rows.0.voidedOn', now()->toDateString())
            ->where('payments.rows.0.voidReason', 'Entered twice')
            ->where('payments.rows.1.id', $old->id)
            ->where('payments.rows.1.customer', $this->tenant->name)
            ->where('payments.rows.1.received', now()->subMonth()->toDateString())
            ->where('payments.rows.1.paysFor', $old->covers_from->toDateString().' – '.$old->covers_until->toDateString())
            ->where('payments.rows.1.receipt', 'R-001')
            ->where('payments.rows.1.recordedBy', 'Finance')
            ->where('payments.rows.1.voidedOn', null)
            ->where('payments.rows.2.amount', '$1,250.00'));

        $this->get(self::PAYMENTS.'?search=beta')->assertInertia(fn (Assert $page) => $page->where('search', 'beta')
            ->where('payments.total', 1)->where('payments.rows.0.customer', 'Beta Trading'));
        $this->get(self::PAYMENTS.'?voided=yes')->assertInertia(fn (Assert $page) => $page->where('voided', 'yes')
            ->where('payments.total', 1)->where('payments.rows.0.id', $new->id));
        $this->get(self::PAYMENTS.'?voided=no')->assertInertia(fn (Assert $page) => $page->where('voided', 'no')->where('payments.total', 2));
        $this->get(self::PAYMENTS.'?voided=maybe')->assertInertia(fn (Assert $page) => $page->where('voided', '')->where('payments.total', 3));
    }

    public function test_a_payment_entered_by_mistake_is_voided_with_a_reason(): void
    {
        $this->signIn(OwnerRole::Owner, 'Aga');
        $payment = app(Payments::class)->record($this->tenant, '49', 1, 'cash', now()->toDateString(), null, null, 'Aga');
        $this->assertNotNull($this->tenant->refresh()->paid_until);

        $this->from(self::PAYMENTS)->post(self::PAYMENTS."/{$payment->id}/void", ['reason' => ''])
            ->assertRedirect('/next/owner/payments')->assertSessionHasErrors('reason');
        $this->post(self::PAYMENTS."/{$payment->id}/void", ['reason' => str_repeat('x', 256)])->assertSessionHasErrors('reason');
        $this->assertNull($payment->refresh()->voided_at);

        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->from(self::PAYMENTS)->post(self::PAYMENTS."/{$payment->id}/void", ['reason' => ' Entered twice '])
            ->assertRedirect('/next/owner/payments')->assertSessionHasNoErrors();
        $this->assertSame('Voided.', session(NoticeDisplay::SESSION_KEY)[0]['title']);
        $payment->refresh();
        $this->assertSame(['Aga', 'Entered twice'], [$payment->voided_by, $payment->void_reason]);
        $this->assertNull($this->tenant->refresh()->paid_until, 'Its month comes off the paid period');

        // Voided once only: the second time is refused with the reason.
        session()->forget(NoticeDisplay::SESSION_KEY);
        $this->from(self::PAYMENTS)->post(self::PAYMENTS."/{$payment->id}/void", ['reason' => 'Again'])->assertRedirect('/next/owner/payments');
        $notice = session(NoticeDisplay::SESSION_KEY)[0];
        $this->assertSame('danger', $notice['level']);
        $this->assertStringContainsString('Only the latest payment', $notice['title']);
        $this->assertSame('Entered twice', $payment->refresh()->void_reason);

        $this->post(self::PAYMENTS.'/999999/void', ['reason' => 'Gone'])->assertNotFound();
    }

    public function test_support_never_sees_payments(): void
    {
        $payment = app(Payments::class)->record($this->tenant, '49', 1, 'cash', now()->toDateString(), null, null, 'Owner');
        $this->signIn(OwnerRole::Support);

        $this->get(self::PAYMENTS)->assertForbidden()->assertSee('Only the owner and finance staff can see payments');
        $this->post(self::PAYMENTS."/{$payment->id}/void", ['reason' => 'No'])->assertForbidden();
        $this->assertNull($payment->refresh()->voided_at);
    }

    public function test_the_owner_lists_and_downloads_backups(): void
    {
        $this->signIn(OwnerRole::Owner);
        $final = $this->backup('Gone Ltd', 'gone', 'deleted', 2048, now()->subDays(2));
        $before = $this->backup($this->tenant->name, 'acme', 'update', 5 * 1024 * 1024, now()->subDay(), 'Aga');

        $this->get(self::BACKUPS)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Backups')
            ->where('backups.total', 2)
            ->where('backups.rows.0.id', $before->id)
            ->where('backups.rows.0.why', 'Before an update')
            ->where('backups.rows.0.by', 'Aga')
            ->where('backups.rows.0.size', '5 MB')
            ->where('backups.rows.0.made', $before->created_at->format('Y-m-d H:i'))
            ->where('backups.rows.0.downloadUrl', "/next/owner/backups/{$before->id}/download")
            ->where('backups.rows.1.customer', 'Gone Ltd')
            ->where('backups.rows.1.subdomain', 'gone')
            ->where('backups.rows.1.why', 'Final backup on delete')
            ->where('backups.rows.1.size', '2 KB')
            ->where('backups.rows.1.removedOn', now()->addDays(88)->toDateString()));

        $this->get(self::BACKUPS.'?search=gone')->assertInertia(fn (Assert $page) => $page->where('search', 'gone')
            ->where('backups.total', 1)->where('backups.rows.0.id', $final->id));

        $response = $this->get(self::BACKUPS."/{$final->id}/download")->assertOk()->assertDownload(basename($final->path));
        $this->assertSame('dump of Gone Ltd', $response->streamedContent());

        Backups::disk()->delete($final->path);
        $this->get(self::BACKUPS."/{$final->id}/download")->assertNotFound()->assertSee('The backup file is no longer on the server');
        $this->get(self::BACKUPS.'/999999/download')->assertNotFound()->assertSee('This backup no longer exists');
    }

    public function test_only_the_owner_sees_backups(): void
    {
        $backup = $this->backup('Gone Ltd', 'gone', 'deleted', 2048, now());
        foreach ([OwnerRole::Finance, OwnerRole::Support] as $role) {
            $this->signIn($role);
            $this->get(self::BACKUPS)->assertForbidden()->assertSee('Only the owner can see customers');
            $this->get(self::BACKUPS."/{$backup->id}/download")->assertForbidden();
        }
    }

    public function test_the_old_addresses_lead_to_the_react_screens(): void
    {
        $this->signIn(OwnerRole::Owner);

        $this->get('http://zanix.test/owner/payments')->assertRedirect('/next/owner/payments');
        $this->get('http://zanix.test/owner/backups')->assertRedirect('/next/owner/backups');
        $this->assertSame('http://zanix.test/next/owner/payments', PaymentResource::getUrl());
        $this->assertSame('http://zanix.test/next/owner/backups', BackupResource::getUrl());
    }

    private function backup(string $customer, string $subdomain, string $reason, int $size, mixed $made, ?string $by = null): TenantBackup
    {
        $path = 'backups/test-'.Str::random(12).'.dump';
        Backups::disk()->put($path, "dump of {$customer}");
        $this->files[] = $path;
        $id = DB::connection(config('tenancy.database.central_connection'))->table('tenant_backups')->insertGetId([
            'tenant_id' => $subdomain, 'tenant_name' => $customer, 'subdomain' => $subdomain, 'path' => $path, 'size' => $size, 'reason' => $reason,
            'delete_after' => $made->copy()->addDays(Backups::KEEP_DAYS)->toDateString(), 'made_by' => $by, 'created_at' => $made, 'updated_at' => $made,
        ]);

        return TenantBackup::query()->findOrFail($id);
    }

    private function signIn(OwnerRole $role, ?string $name = null): OwnerUser
    {
        $owner = OwnerUser::factory()->create(['role' => $role, 'name' => $name ?? ucfirst($role->value)]);
        $owner->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($owner, 'owner');

        return $owner;
    }
}

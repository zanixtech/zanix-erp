<?php

namespace Tests\Feature\Owner;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Payments\PaymentResource;
use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Filament\Owner\Widgets\CustomerStats;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Metadata\MetadataTestCase;

class PaymentsRolesTest extends MetadataTestCase
{
    private const LIST = 'http://zanix.test/next/owner/customers';

    protected function setUp(): void
    {
        parent::setUp();
        $plan = Plan::query()->create(['name' => 'Business', 'monthly_price' => 49, 'yearly_price' => 480, 'storage_mb' => 1024, 'modules' => array_keys(Plan::OPTIONAL_MODULES)]);
        $this->tenant->forceFill(['plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'status' => TenantStatus::ReadOnly, 'paid_until' => null, 'trial_ends_at' => now()->subDay()])->save();
        tenancy()->end();
        Filament::setCurrentPanel('owner');
    }

    public function test_payments_extend_the_paid_period_and_a_mistake_is_voided(): void
    {
        $this->as(OwnerRole::Finance);
        $row = $this->customerRow();
        $this->assertSame(['amount' => '49.00', 'months' => 1, 'gateway' => 'cash', 'received_on' => now()->toDateString()], $row['defaults']['payment'], 'The plan\'s price, in cash, today');
        $this->post(self::LIST.'/'.$this->tenant->id.'/payment', ['amount' => '0', 'months' => 37, 'gateway' => 'card', 'received_on' => now()->toDateString()])
            ->assertSessionHasErrors(['amount', 'months', 'gateway']);
        $this->post(self::LIST.'/'.$this->tenant->id.'/payment', ['amount' => '49', 'months' => 1, 'gateway' => 'cash',
            'received_on' => now()->toDateString(), 'reference' => 'R-001'])->assertSessionHasNoErrors();
        $this->assertSame('Finance', SubscriptionPayment::query()->sole()->recorded_by);

        $this->tenant->refresh();
        $this->assertSame([TenantStatus::Active, now()->addMonthNoOverflow()->subDay()->toDateString()], [$this->tenant->status, $this->tenant->paid_until->toDateString()]);

        $second = app(Payments::class)->record($this->tenant, '49', 1, 'cash', now()->toDateString(), null, null, 'Finance');
        $this->assertSame($this->tenant->refresh()->paid_until->toDateString(), $second->covers_until->toDateString());
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), $second->covers_from->toDateString(), 'Extends from the end of the paid period');

        $first = SubscriptionPayment::query()->orderBy('id')->first();
        try {
            app(Payments::class)->void($first, 'Typo', 'Finance');
            $this->fail();
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only the latest payment', $e->errors()['payment'][0]);
        }
        app(Payments::class)->void($second, 'Entered twice', 'Finance');
        $this->assertSame($first->covers_until->toDateString(), $this->tenant->refresh()->paid_until->toDateString());
        $this->assertSame('98.00', number_format((float) SubscriptionPayment::query()->sum('amount'), 2, '.', ''), 'Voided, not deleted');

        Livewire::test(CustomerStats::class)->assertSee('Received this month')->assertSee('$49.00');
    }

    public function test_support_never_sees_money_and_finance_doesnt_suspend_or_delete(): void
    {
        $this->as(OwnerRole::Support);
        $this->assertFalse(PaymentResource::canAccess());
        $this->assertFalse(PlanResource::canAccess());
        $this->assertFalse(StaffResource::canAccess());
        Livewire::test(CustomerStats::class)->assertDontSee('Received this month')->assertDontSee('Expected per month');
        $can = $this->customerRow()['can'];
        $this->assertSame([false, true, false, true], [$can['payment'], $can['suspend'], $can['delete'], $this->canCreate()]);
        $this->post(self::LIST.'/'.$this->tenant->id.'/payment', ['amount' => '49', 'months' => 1, 'gateway' => 'cash', 'received_on' => now()->toDateString()])
            ->assertForbidden()->assertSee('Your role (Support) can');
        $this->delete(self::LIST.'/'.$this->tenant->id, ['confirm' => $this->tenant->name])->assertForbidden();
        $this->assertSame(0, SubscriptionPayment::query()->count());

        $this->as(OwnerRole::Finance);
        $this->assertTrue(PaymentResource::canAccess());
        $can = $this->customerRow()['can'];
        $this->assertSame([true, false, false, false, false], [$can['payment'], $can['suspend'], $can['plan'], $can['extendTrial'], $this->canCreate()], 'Finance doesn\'t extend trials either');
        $this->post(self::LIST.'/'.$this->tenant->id.'/suspend', ['reason' => 'No.'])->assertForbidden();
        $this->post(self::LIST.'/'.$this->tenant->id.'/plan', ['plan_id' => $this->tenant->plan_id, 'billing_cycle' => 'yearly'])->assertForbidden();
        $this->post(self::LIST, ['company' => 'Nope'])->assertForbidden();
        $this->assertSame(TenantStatus::ReadOnly, $this->tenant->refresh()->status);

        $this->as(OwnerRole::Owner);
        $this->assertSame(['plan' => true, 'extendTrial' => true, 'payment' => true, 'update' => false, 'suspend' => true, 'resume' => false, 'cancel' => true, 'undoCancel' => false,
            'delete' => true], $this->customerRow()['can'], 'Owners do everything the customer\'s status allows');
    }

    public function test_the_portal_always_keeps_one_active_owner(): void
    {
        $owner = $this->as(OwnerRole::Owner);
        $this->put('http://zanix.test/next/owner/staff/'.$owner->id, ['name' => $owner->name, 'email' => $owner->email, 'role' => OwnerRole::Support->value, 'is_active' => true])
            ->assertSessionHasErrors(['role' => 'Owner is the only active owner. Make someone else an owner first.']);
        $this->assertSame(OwnerRole::Owner, $owner->refresh()->role);

        OwnerUser::factory()->create(['role' => OwnerRole::Owner]);
        $this->put('http://zanix.test/next/owner/staff/'.$owner->id, ['name' => $owner->name, 'email' => $owner->email, 'role' => OwnerRole::Support->value, 'is_active' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(OwnerRole::Support, $owner->refresh()->role);
    }

    private function as(OwnerRole $role): OwnerUser
    {
        $user = OwnerUser::factory()->create(['role' => $role, 'name' => ucfirst($role->value)]);
        $user->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey());
        $this->actingAs($user, 'owner');
        $this->withoutVite();

        return $user;
    }

    /** @return array<string, mixed> Acme's row on the React customer list */
    private function customerRow(): array
    {
        return collect($this->get(self::LIST)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Owner/Customers'))->inertiaProps('customers.rows'))
            ->firstWhere('id', $this->tenant->id);
    }

    private function canCreate(): bool
    {
        return $this->get(self::LIST)->assertOk()->inertiaProps('canCreate');
    }
}

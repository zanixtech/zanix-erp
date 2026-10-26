<?php

namespace Tests\Feature\Owner;

use App\Billing\Payments;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Customers\Pages\ListCustomers;
use App\Filament\Owner\Resources\Payments\PaymentResource;
use App\Filament\Owner\Resources\Plans\PlanResource;
use App\Filament\Owner\Resources\Staff\Pages\EditStaff;
use App\Filament\Owner\Resources\Staff\StaffResource;
use App\Filament\Owner\Widgets\CustomerStats;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Metadata\MetadataTestCase;

class PaymentsRolesTest extends MetadataTestCase
{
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
        Livewire::test(ListCustomers::class)->callTableAction('recordPayment', $this->tenant, ['amount' => '49', 'months' => 1, 'gateway' => 'cash',
            'received_on' => now()->toDateString(), 'reference' => 'R-001'])->assertHasNoTableActionErrors();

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
        Livewire::test(ListCustomers::class)->assertTableActionHidden('recordPayment', $this->tenant)->assertTableActionVisible('suspend', $this->tenant)
            ->assertTableActionHidden('delete', $this->tenant);

        $this->as(OwnerRole::Finance);
        $this->assertTrue(PaymentResource::canAccess());
        Livewire::test(ListCustomers::class)->assertTableActionVisible('recordPayment', $this->tenant)->assertTableActionHidden('suspend', $this->tenant)
            ->assertTableActionHidden('changePlan', $this->tenant)->assertActionHidden('newCustomer');
    }

    public function test_the_portal_always_keeps_one_active_owner(): void
    {
        $owner = $this->as(OwnerRole::Owner);
        Livewire::test(EditStaff::class, ['record' => $owner->id])->fillForm(['role' => OwnerRole::Support->value])->call('save')->assertNotified();
        $this->assertSame(OwnerRole::Owner, $owner->refresh()->role);

        OwnerUser::factory()->create(['role' => OwnerRole::Owner]);
        Livewire::test(EditStaff::class, ['record' => $owner->id])->fillForm(['role' => OwnerRole::Support->value])->call('save')->assertHasNoFormErrors();
        $this->assertSame(OwnerRole::Support, $owner->refresh()->role);
    }

    private function as(OwnerRole $role): OwnerUser
    {
        $user = OwnerUser::factory()->create(['role' => $role, 'name' => ucfirst($role->value)]);
        $this->actingAs($user, 'owner');

        return $user;
    }
}

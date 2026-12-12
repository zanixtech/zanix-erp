<?php

namespace App\Owner;

use App\Billing\Lifecycle;
use App\Billing\Payments;
use App\Billing\PlanChanges;
use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Models\Plan;
use App\Models\Tenant;
use App\Notices\Notice;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use App\Updates\Releases;
use App\Updates\UpdateLauncher;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * What the Zanix team does with a customer in the owner portal (spec §8.1–8.3,
 * §8.7): who may do what, and the steps themselves. The React screen uses it,
 * so the rules and the messages stay in one place.
 * Each step returns the notice to show; bad input is a ValidationException on
 * the form field it is about.
 */
final class Customers
{
    /** The steps on a customer's row. */
    public const ACTIONS = ['plan', 'extendTrial', 'payment', 'update', 'suspend', 'resume', 'cancel', 'undoCancel', 'delete'];

    public function __construct(
        private readonly Lifecycle $lifecycle,
        private readonly Payments $payments,
        private readonly PlanChanges $planChanges,
        private readonly Releases $releases,
    ) {}

    /** The role's part (spec §8.7): support never touches money, finance doesn't manage customers, only owners delete. "create" is the New customer step. */
    public function roleAllows(?OwnerRole $role, string $action): bool
    {
        return match ($action) {
            'payment' => (bool) $role?->seesMoney(),
            'delete' => (bool) $role?->isOwner(),
            default => (bool) $role?->managesCustomers(),
        };
    }

    /**
     * Whether the step makes sense for the customer as it is now.
     *
     * @param  array<string, mixed>|false|null  $pending  Releases::pendingFor() when already known; false looks it up
     */
    public function stateAllows(Tenant $tenant, string $action, array|false|null $pending = false): bool
    {
        return match ($action) {
            'extendTrial' => $tenant->status === TenantStatus::Trial || ($tenant->status === TenantStatus::ReadOnly && ! $tenant->paid_until),
            'payment', 'cancel' => $tenant->status !== TenantStatus::Cancelled,
            'update' => ! $tenant->updating_since && ($pending === false ? $this->releases->pendingFor($tenant) : $pending),
            'suspend' => ! in_array($tenant->status, [TenantStatus::Suspended, TenantStatus::Cancelled], true),
            'resume' => $tenant->status === TenantStatus::Suspended,
            'undoCancel' => $tenant->status === TenantStatus::Cancelled,
            default => true,
        };
    }

    public function allows(Tenant $tenant, string $action, ?OwnerRole $role, array|false|null $pending = false): bool
    {
        return $this->roleAllows($role, $action) && $this->stateAllows($tenant, $action, $pending);
    }

    /**
     * Every step this staff member may take on the customer now.
     *
     * @param  array<string, mixed>|false|null  $pending
     * @return array<string, bool>
     */
    public function allowed(Tenant $tenant, ?OwnerRole $role, array|false|null $pending = false): array
    {
        if ($pending === false) {
            $pending = $this->releases->pendingFor($tenant);
        }

        return collect(self::ACTIONS)->mapWithKeys(fn (string $action) => [$action => $this->allows($tenant, $action, $role, $pending)])->all();
    }

    /** The New customer form's answers, as the provisioner takes them. */
    public static function newTenant(array $data): NewTenant
    {
        return new NewTenant(
            subdomain: strtolower(trim($data['subdomain'])), companyName: trim($data['company']), adminName: trim($data['admin_name']),
            adminEmail: strtolower(trim($data['admin_email'])), adminPassword: $data['admin_password'], currency: $data['currency'], locale: $data['locale'], chart: $data['chart'] ?? null,
        );
    }

    /** @return array<string, string> the ways of paying the team records by hand, key => label */
    public function handGateways(): array
    {
        return collect($this->payments->gateways())->filter->recordedByHand()->map->label()->all();
    }

    /** @return array<string, mixed> the Record payment form's starting answers: one period of the customer's plan, in cash, today */
    public function paymentDefaults(Tenant $tenant): array
    {
        return ['amount' => $tenant->plan ? ($tenant->billing_cycle === 'yearly' ? $tenant->plan->yearly_price : $tenant->plan->monthly_price) : null,
            'months' => $tenant->billing_cycle === 'yearly' ? 12 : 1, 'gateway' => 'cash', 'received_on' => now()->toDateString()];
    }

    /** A new customer made by the Zanix team (spec §8.2): their ERP is ready at once, on a trial; a plan if one is chosen (none: no limits). */
    public function create(NewTenant $data, ?int $planId = null, string $cycle = 'monthly'): Notice
    {
        try {
            $tenant = app(TenantProvisioner::class)->provision($data);
        } catch (ValidationException $e) {
            // The provisioner names its fields after NewTenant; the form's are snake_case.
            $fields = ['companyName' => 'company', 'adminName' => 'admin_name', 'adminEmail' => 'admin_email', 'adminPassword' => 'admin_password'];
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [$fields[$key] ?? $key => $messages])->all());
        }
        if ($planId) {
            $this->planChanges->change($tenant, Plan::query()->findOrFail($planId), $cycle);
        }

        return Notice::success(__(':customer is ready at :url (trial until :date).', ['customer' => $tenant->name, 'url' => $tenant->url(), 'date' => $tenant->trial_ends_at->toDateString()]))->persistent();
    }

    /** Applied at once, or waiting for the customer's administrator to choose who keeps access when the plan allows fewer users. */
    public function changePlan(Tenant $tenant, Plan $plan, string $cycle): Notice
    {
        return $this->planChanges->change($tenant, $plan, $cycle) === 'applied'
            ? Notice::success(__(':customer is now on :plan.', ['customer' => $tenant->name, 'plan' => $plan->name]))
            : Notice::warning(__(':customer has more users than :plan allows. Their administrator is asked to choose who keeps access; the plan changes then.', ['customer' => $tenant->name, 'plan' => $plan->name]));
    }

    public function extendTrial(Tenant $tenant, int $days): Notice
    {
        $this->lifecycle->extendTrial($tenant, $days);

        return Notice::success(__('Trial extended to :date.', ['date' => $tenant->refresh()->trial_ends_at->toDateString()]));
    }

    public function recordPayment(Tenant $tenant, string $amount, int $months, string $gateway, string $receivedOn, ?string $reference, ?string $note, ?string $by): Notice
    {
        $payment = $this->payments->record($tenant, $amount, $months, $gateway, $receivedOn, $reference, $note, $by);

        return Notice::success(__('Payment recorded: :customer is paid until :date.', ['customer' => $tenant->name, 'date' => $payment->covers_until->toDateString()]));
    }

    /** @throws RuntimeException when the update can't start (already updating, the release's code is gone, nothing to update to) */
    public function updateNow(Tenant $tenant, ?string $by): Notice
    {
        $release = $this->releases->pendingFor($tenant)['release'] ?? null;
        if (! $release) {
            throw new RuntimeException(__(':customer already runs the newest published release, so there is nothing to update.', ['customer' => $tenant->name]));
        }
        app(UpdateLauncher::class)->start($tenant, $release, $by);

        return Notice::success(__(':customer is being updated to :version.', ['customer' => $tenant->name, 'version' => $release->version]));
    }

    public function suspend(Tenant $tenant, string $reason): Notice
    {
        $this->lifecycle->suspend($tenant, $reason);

        return Notice::success(__(':customer is suspended; it can be resumed.', ['customer' => $tenant->name]));
    }

    public function resume(Tenant $tenant): Notice
    {
        $this->lifecycle->resume($tenant);

        return Notice::success(__(':customer is back.', ['customer' => $tenant->name]));
    }

    public function cancel(Tenant $tenant): Notice
    {
        $this->lifecycle->cancel($tenant);

        return Notice::success(__(':customer is cancelled; the data is deleted on :date.', ['customer' => $tenant->name, 'date' => $tenant->refresh()->delete_after->toDateString()]));
    }

    public function undoCancel(Tenant $tenant): Notice
    {
        $this->lifecycle->undoCancel($tenant);

        return Notice::success(__(':customer is no longer cancelled.', ['customer' => $tenant->name]));
    }

    /** Deleted now, after a final backup; the customer's name, typed exactly, confirms it. */
    public function delete(Tenant $tenant, ?string $typedName, ?string $by): Notice
    {
        if ($typedName !== $tenant->name) {
            throw ValidationException::withMessages(['confirm' => __('Type the name exactly: :name', ['name' => $tenant->name])]);
        }
        $backup = $this->lifecycle->delete($tenant, $by);

        return Notice::success(__(':customer was deleted. Final backup: :file.', ['customer' => $backup->tenant_name, 'file' => basename($backup->path)]));
    }
}

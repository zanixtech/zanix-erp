<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Enums\TenantStatus;
use App\Filament\Owner\Resources\Customers\CustomerResource;
use App\Filament\Owner\Resources\Customers\Pages\ListCustomers;
use App\Frontend\Area;
use App\Frontend\Paged;
use App\Http\Controllers\WebsiteController;
use App\Models\Plan;
use App\Models\Tenant;
use App\Notices\Notice;
use App\Owner\Customers;
use App\Updates\Releases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Zanix customers in the owner portal (spec §8.1–8.3, §8.7): the list, and each step on a customer through App\Owner\Customers. */
final class CustomersController
{
    private const PER_PAGE = 25;

    public function __construct(private readonly Customers $customers, private readonly Releases $releases) {}

    public function index(Request $request): Response
    {
        $search = trim($request->string('search')->toString());
        $behind = $request->boolean('behind');
        $role = OwnerRole::current();
        $base = Area::Owner->url('customers');

        $page = Tenant::query()->with(['domains', 'plan', 'pendingPlan'])
            ->when($search !== '', fn ($q) => $q->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            // Customers that haven't taken the newest published release (spec §4.8).
            ->when($behind, fn ($q) => $q->whereRaw(
                'coalesce((select r.id from releases r where r.version = tenants.app_version), 0) < (select coalesce(max(id), 0) from releases where published_at is not null)'))
            ->orderByDesc('created_at')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Owner/Customers', [
            'search' => $search,
            'behind' => $behind,
            'customers' => Paged::of($page, fn (Tenant $t) => $this->row($t, $role)),
            'plans' => Plan::query()->where('is_active', true)->orderBy('sort')->get(['id', 'name'])
                ->map(fn (Plan $p) => ['value' => (string) $p->id, 'label' => $p->name])->all(),
            'gateways' => collect(CustomerResource::handGateways())->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'charts' => collect(WebsiteController::charts())->map(fn (array $c, string $key) => ['value' => $key, 'label' => $c['name'], 'help' => $c['help']])->values()->all(),
            'defaultChart' => (string) config('zanix.default_chart'),
            'domain' => '.'.config('zanix.domain'),
            'canCreate' => $this->customers->roleAllows($role, 'create'),
            'url' => $base,
        ]);
    }

    /** A new customer: their ERP is ready at once, on a trial (spec §8.2). */
    public function store(Request $request): RedirectResponse
    {
        $this->authorizeRole('create');
        $data = $request->validate([
            'company' => ['required', 'string', 'max:140'],
            'subdomain' => ['required', 'string', 'max:63'],
            'admin_name' => ['required', 'string', 'max:140'],
            'admin_email' => ['required', 'email'],
            'admin_password' => ['required', 'string', 'min:10'],
            'currency' => ['required', Rule::in(['IQD', 'USD'])],
            'chart' => ['required', Rule::in(array_keys(WebsiteController::charts()))],
            'locale' => ['required', Rule::in(['ckb', 'ar', 'en'])],
            'plan_id' => ['nullable', Rule::exists(Plan::class, 'id')->where('is_active', true)],
            'billing_cycle' => ['nullable', Rule::in(['monthly', 'yearly'])],
        ], [], [
            'company' => __('Company name'), 'subdomain' => __('Address'), 'admin_name' => __('Administrator\'s name'), 'admin_email' => __('Administrator\'s email'),
            'admin_password' => __('First password'), 'currency' => __('Main currency'), 'chart' => __('Chart of accounts'), 'locale' => __('Language'),
            'plan_id' => __('Plan'), 'billing_cycle' => __('Billed'),
        ]);

        $this->customers->create(ListCustomers::newTenant($data), filled($data['plan_id'] ?? null) ? (int) $data['plan_id'] : null, $data['billing_cycle'] ?? 'monthly')->send();

        return back();
    }

    public function plan(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'plan');
        $data = $request->validate([
            'plan_id' => ['required', Rule::exists(Plan::class, 'id')->where('is_active', true)],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
        ], [], ['plan_id' => __('Plan'), 'billing_cycle' => __('Billed')]);

        $this->customers->changePlan($tenant, Plan::query()->findOrFail($data['plan_id']), $data['billing_cycle'])->send();

        return back();
    }

    public function extendTrial(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'extendTrial');
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:90']], [], ['days' => __('Days')]);

        $this->customers->extendTrial($tenant, (int) $data['days'])->send();

        return back();
    }

    public function payment(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'payment');
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'months' => ['required', 'integer', 'min:1', 'max:36'],
            'gateway' => ['required', Rule::in(array_keys(CustomerResource::handGateways()))],
            'received_on' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:140'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], [
            'amount' => __('Amount (USD)'), 'months' => __('Months it pays for'), 'gateway' => __('Paid by'), 'received_on' => __('Received on'),
            'reference' => __('Receipt number'), 'note' => __('Note'),
        ]);

        $this->customers->recordPayment($tenant, (string) $data['amount'], (int) $data['months'], $data['gateway'], $data['received_on'],
            $data['reference'] ?? null, $data['note'] ?? null, $this->by($request))->send();

        return back();
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'update');
        try {
            $this->customers->updateNow($tenant, $this->by($request))->send();
        } catch (RuntimeException $e) {
            Notice::danger($e->getMessage())->send();
        }

        return back();
    }

    public function suspend(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'suspend');
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => __('Why (shown to the customer)')]);

        $this->customers->suspend($tenant, $data['reason'])->send();

        return back();
    }

    public function resume(string $id): RedirectResponse
    {
        $this->customers->resume($this->customer($id, 'resume'))->send();

        return back();
    }

    public function cancel(string $id): RedirectResponse
    {
        $this->customers->cancel($this->customer($id, 'cancel'))->send();

        return back();
    }

    public function undoCancel(string $id): RedirectResponse
    {
        $this->customers->undoCancel($this->customer($id, 'undoCancel'))->send();

        return back();
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $tenant = $this->customer($id, 'delete');
        $this->customers->delete($tenant, $request->string('confirm')->toString(), $this->by($request))->send();

        return back();
    }

    /** @return array<string, mixed> */
    private function row(Tenant $t, ?OwnerRole $role): array
    {
        $pending = $this->releases->pendingFor($t);

        return [
            'id' => $t->id,
            'name' => $t->name,
            'phone' => $t->phone,
            'address' => $t->subdomain(),
            'status' => [
                'label' => __(str($t->status->value)->headline()->toString()),
                'tone' => match ($t->status) {
                    TenantStatus::Active => 'green', TenantStatus::Trial => 'blue', TenantStatus::ReadOnly => 'amber', default => 'red',
                },
                'line' => match ($t->status) {
                    TenantStatus::Trial => __('Trial until :date', ['date' => $t->trial_ends_at?->toDateString()]),
                    TenantStatus::Active => __('Paid until :date', ['date' => $t->paid_until?->toDateString()]),
                    TenantStatus::Cancelled => __('Deleted on :date', ['date' => $t->delete_after?->toDateString()]),
                    default => $t->status_reason,
                },
            ],
            'plan' => $t->plan?->name,
            'pendingPlan' => $t->pendingPlan ? __('Changing to :plan: waiting for the customer to choose users', ['plan' => $t->pendingPlan->name]) : null,
            'billed' => $t->billing_cycle === 'yearly' ? __('Yearly') : __('Monthly'),
            'since' => $t->created_at?->toDateString(),
            'version' => $t->app_version,
            'versionLine' => $t->updating_since ? __('Updating to :version', ['version' => $t->update_target])
                : ($pending ? trans_choice(':count update waiting (to :version)|:count updates waiting (to :version)', $pending['waiting']->count(), ['version' => $pending['release']->version]) : __('Up to date')),
            'behind' => (bool) $pending,
            'updateTo' => $pending ? $pending['release']->version : null,
            'can' => $this->customers->allowed($t, $role, $pending),
            'defaults' => [
                'plan_id' => $t->plan_id ? (string) $t->plan_id : '',
                'billing_cycle' => $t->billing_cycle === 'yearly' ? 'yearly' : 'monthly',
                'payment' => ['amount' => '', ...array_filter(CustomerResource::paymentDefaults($t), fn ($v) => $v !== null)],
            ],
        ];
    }

    /** The customer, when this staff member may take this step on it now. */
    private function customer(string $id, string $action): Tenant
    {
        $this->authorizeRole($action);
        $tenant = Tenant::query()->with(['domains', 'plan'])->find($id)
            ?? abort(404, __('This customer no longer exists; it may have been deleted. Open the customer list again.'));
        if (! $this->customers->stateAllows($tenant, $action)) {
            throw ValidationException::withMessages(['status' => __('This step isn\'t possible for :customer now (:status). Open the customer list again to see what can be done.',
                ['customer' => $tenant->name, 'status' => __(str($tenant->status->value)->headline()->toString())])]);
        }

        return $tenant;
    }

    private function authorizeRole(string $action): void
    {
        $role = OwnerRole::current();
        abort_unless($this->customers->roleAllows($role, $action), 403, __('Your role (:role) can\'t do this with customers. Ask an owner of the portal to do it, or to change your role.', ['role' => $role?->label() ?? '—']));
    }

    private function by(Request $request): ?string
    {
        return $request->user('owner')?->name;
    }
}

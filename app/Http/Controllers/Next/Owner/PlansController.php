<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\ReactUrl;
use App\Models\Plan;
use App\Models\Tenant;
use App\Notices\Notice;
use App\Owner\Plans;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Owner portal → Plans (spec §8.1): prices and limits, changed at any time. Staff who see money only (not support). */
final class PlansController
{
    public function index(Request $request): Response
    {
        $this->allow();
        $search = trim($request->string('search')->toString());
        $customers = Tenant::query()->whereNotNull('plan_id')->groupBy('plan_id')->selectRaw('plan_id, count(*) as n')->pluck('n', 'plan_id');

        return Inertia::render('Owner/Plans', [
            'plans' => Plan::query()
                ->when($search !== '', fn ($q) => $q->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
                ->orderBy('sort')->orderBy('name')->get()
                ->map(fn (Plan $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'monthly' => $this->usd($p->monthly_price),
                    'yearly' => $this->usd($p->yearly_price),
                    'users' => $p->max_users,
                    'companies' => $p->max_companies,
                    'storage' => $p->storage_mb >= 1024 ? round($p->storage_mb / 1024, 1).' GB' : $p->storage_mb.' MB',
                    'modules' => array_values(array_map(fn (string $m) => __(Plan::OPTIONAL_MODULES[$m] ?? $m), $p->modules ?? [])),
                    'customers' => (int) ($customers[$p->id] ?? 0),
                    'active' => (bool) $p->is_active,
                    'editUrl' => $this->url("{$p->id}/edit"),
                ])->all(),
            'search' => $search,
            'createUrl' => $this->url('create'),
        ]);
    }

    public function create(): Response
    {
        $this->allow();

        return $this->form(null);
    }

    public function edit(int $id): Response
    {
        $this->allow();

        return $this->form(Plan::query()->findOrFail($id));
    }

    public function store(Request $request, Plans $plans): RedirectResponse
    {
        $this->allow();
        $plans->save(null, $this->input($request));
        Notice::success(__('Saved.'))->send();

        return redirect($this->url());
    }

    public function update(Request $request, Plans $plans, int $id): RedirectResponse
    {
        $this->allow();
        $plans->save(Plan::query()->findOrFail($id), $this->input($request));
        Notice::success(__('Saved.'))->send();

        return redirect($this->url());
    }

    private function form(?Plan $plan): Response
    {
        return Inertia::render('Owner/PlanForm', [
            'plan' => $plan ? [
                'id' => $plan->id,
                'name' => $plan->name,
                'sort' => (string) ($plan->sort ?? 0),
                'description' => (string) $plan->description,
                'monthly_price' => (string) $plan->monthly_price,
                'yearly_price' => (string) $plan->yearly_price,
                'max_users' => $plan->max_users === null ? '' : (string) $plan->max_users,
                'max_companies' => $plan->max_companies === null ? '' : (string) $plan->max_companies,
                'storage_mb' => (string) $plan->storage_mb,
                'modules' => array_values($plan->modules ?? []),
                'is_public' => (bool) $plan->is_public,
                'is_active' => (bool) $plan->is_active,
            ] : null,
            'modules' => collect(Plan::OPTIONAL_MODULES)->map(fn (string $label, string $value) => ['value' => $value, 'label' => __($label)])->values()->all(),
            'saveUrl' => $this->url($plan ? (string) $plan->id : ''),
            'listUrl' => $this->url(),
        ]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->only(['name', 'sort', 'description', 'monthly_price', 'yearly_price', 'max_users', 'max_companies', 'storage_mb', 'modules', 'is_public', 'is_active']);
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->seesMoney(), 403, __('Only the owner and finance staff can see plans and prices. Ask the owner if you need them.'));
    }

    private function usd(string|float|null $amount): string
    {
        return '$'.number_format((float) $amount, 2);
    }

    private function url(string $rest = ''): string
    {
        return ReactUrl::to(rtrim(config('zanix.owner_path').'/plans/'.$rest, '/'), absolute: false);
    }
}

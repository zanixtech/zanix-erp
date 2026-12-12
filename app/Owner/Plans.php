<?php

namespace App\Owner;

use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Plans and their prices and limits (spec §8.1), saved from the owner portal
 * (the React screen and the Filament pages until Filament is removed).
 */
final class Plans
{
    /**
     * Creates the plan, or changes it; a changed storage limit reaches the
     * customers already on the plan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function save(?Plan $plan, array $data): Plan
    {
        $values = $this->validate($plan, $data);

        return DB::connection((new Plan)->getConnectionName())->transaction(function () use ($plan, $values) {
            $plan ??= new Plan;
            $plan->fill($values)->save();

            if ($plan->wasChanged('storage_mb') && ! $plan->wasRecentlyCreated) {
                Tenant::query()->where('plan_id', $plan->id)->update(['storage_limit_mb' => $plan->storage_mb]);
            }

            return $plan;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(?Plan $plan, array $data): array
    {
        foreach (['description', 'max_users', 'max_companies', 'sort'] as $optional) {
            if (($data[$optional] ?? null) === '') {
                $data[$optional] = null;
            }
        }

        $values = Validator::make($data, [
            'name' => ['required', 'string', 'max:100', Rule::unique(Plan::class, 'name')->ignore($plan?->id)],
            'sort' => ['nullable', 'integer', 'min:0'],
            'description' => ['nullable', 'string', 'max:500'],
            'monthly_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'yearly_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'max_companies' => ['nullable', 'integer', 'min:1'],
            'storage_mb' => ['required', 'integer', 'min:1'],
            'modules' => ['nullable', 'array'],
            'modules.*' => ['string', Rule::in(array_keys(Plan::OPTIONAL_MODULES))],
            'is_public' => ['boolean'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => __('A plan named ":name" already exists. Choose another name.', ['name' => (string) ($data['name'] ?? '')]),
            'modules.*.in' => __('":module" is not a module a plan can include. Choose from the list.', ['module' => ':input']),
        ], [
            'name' => __('Plan name'),
            'sort' => __('Order on the website'),
            'description' => __('Description'),
            'monthly_price' => __('Price per month'),
            'yearly_price' => __('Price per year'),
            'max_users' => __('Active users'),
            'max_companies' => __('Companies'),
            'storage_mb' => __('Storage (MB)'),
            'modules' => __('Modules'),
        ])->validate();

        // Kept in the order of the list, whatever order they were ticked in.
        $values['modules'] = array_values(array_intersect(array_keys(Plan::OPTIONAL_MODULES), $values['modules'] ?? []));
        $values['sort'] ??= 0;
        foreach (['is_public', 'is_active'] as $flag) {
            if (array_key_exists($flag, $values)) {
                $values[$flag] = (bool) $values[$flag];
            }
        }

        return $values;
    }
}

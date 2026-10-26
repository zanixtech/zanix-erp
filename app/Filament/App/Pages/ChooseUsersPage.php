<?php

namespace App\Filament\App\Pages;

use App\Billing\PlanChanges;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/** A waiting downgrade (spec §8.1): the administrator chooses which users keep access; the others are switched off, not deleted. */
class ChooseUsersPage extends Page
{
    protected string $view = 'filament.app.pages.choose-users';

    protected static ?string $slug = 'settings/plan-users';

    protected static bool $shouldRegisterNavigation = false;

    /** @var list<int> */
    public array $keep = [];

    public static function canAccess(): bool
    {
        $tenant = tenant();

        return auth()->user()?->is_admin && $tenant instanceof Tenant && $tenant->pending_plan_id;
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'settings.plan-users';
    }

    public function getTitle(): string|Htmlable
    {
        return __('Choose who keeps access');
    }

    public function mount(): void
    {
        $this->keep = User::query()->where('is_active', true)->orderByDesc('is_admin')->orderByDesc('updated_at')->limit((int) ($this->plan()->max_users ?? 0))->pluck('id')->all();
    }

    public function plan(): Plan
    {
        return Plan::query()->findOrFail(tenant()->pending_plan_id);
    }

    public function users()
    {
        return User::query()->where('is_active', true)->orderBy('name')->get();
    }

    public function save(): void
    {
        $plan = $this->plan()->name; // the pending plan, before it applies
        try {
            app(PlanChanges::class)->keepUsers(tenant(), $this->keep, auth()->user());
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first())->send();

            return;
        }
        Notification::make()->success()->title(__('Done. The :plan plan now applies.', ['plan' => $plan]))->send();
        $this->redirect(filament()->getUrl());
    }
}

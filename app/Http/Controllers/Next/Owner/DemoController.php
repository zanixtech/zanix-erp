<?php

namespace App\Http\Controllers\Next\Owner;

use App\Enums\OwnerRole;
use App\Frontend\Area;
use App\Jobs\ResetDemo;
use App\Models\Tenant;
use App\Notices\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/** Owner portal → Demo (spec §9.1): where the shared demo company is, when it was last reset, and Reset. For the owner and support. */
final class DemoController
{
    public function index(): Response
    {
        $this->allow();
        $demo = $this->demo();
        $resetAt = Cache::get('zanix.demo.reset_at');

        return Inertia::render('Owner/Demo', [
            'demo' => $demo ? [
                'address' => $demo->url(),
                'enterUrl' => $demo->url('demo'),
                'lastReset' => $resetAt ? Carbon::parse($resetAt)->format('Y-m-d H:i') : null,
            ] : null,
            'resetting' => (bool) Cache::get('zanix.demo.resetting'),
            'resetUrl' => Area::Owner->url('demo/reset'),
        ]);
    }

    /** Starts a reset in the background; the owner gets a notification when it's done. */
    public function reset(Request $request): RedirectResponse
    {
        $this->allow();
        if (Cache::get('zanix.demo.resetting')) {
            Notice::warning(__('The demo is already being reset. Wait for the notification that it\'s done, then try again if needed.'))->send();

            return back();
        }
        Cache::put('zanix.demo.resetting', true, now()->addMinutes(15));
        ResetDemo::dispatch((int) $request->user('owner')?->id);
        Notice::success(__('Resetting the demo…'))->send();

        return back();
    }

    private function demo(): ?Tenant
    {
        return Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', config('zanix.demo_subdomain')))->first();
    }

    private function allow(): void
    {
        abort_unless((bool) OwnerRole::current()?->managesCustomers(), 403, __('Only the owner and support staff can manage the demo. Ask the owner if it needs a reset.'));
    }
}

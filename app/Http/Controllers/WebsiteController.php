<?php

namespace App\Http\Controllers;

use App\Accounting\ChartOfAccounts;
use App\Billing\PlanChanges;
use App\Models\Language;
use App\Models\OwnerUser;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\CurrencyCatalog;
use App\Tenancy\NewTenant;
use App\Tenancy\TenantProvisioner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The public website (spec §9.1): what Zanix does, the plans and their
 * prices (from the owner portal), and a signup that makes the customer's
 * Zanix on its own address at once, on a 14-day trial.
 */
class WebsiteController
{
    public function home(Request $request): View
    {
        $this->locale($request);

        return view('website.home', ['plans' => $this->plans(), 'demo' => $this->demoUrl()]);
    }

    public function signup(Request $request): View
    {
        $this->locale($request);

        return view('website.signup', [
            'plans' => $this->plans(), 'chosen' => $request->query('plan'), 'demo' => $this->demoUrl(),
            'currencies' => collect(['IQD', 'USD'])->intersect(CurrencyCatalog::activeCodes())->values()->all(),
            'started' => Crypt::encryptString((string) now()->timestamp), // a form filled in under 3 seconds is a bot
            'charts' => self::charts(),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $this->locale($request);
        $data = $request->validate([
            'company' => ['required', 'string', 'max:140'], 'subdomain' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:140'], 'email' => ['required', 'email', 'max:190'], 'phone' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string', 'min:10', 'confirmed'], 'currency' => ['required', 'in:IQD,USD'], 'chart' => ['required', 'in:'.implode(',', array_keys(ChartOfAccounts::templates()))],
            'plan_id' => ['nullable', 'integer'], 'billing_cycle' => ['nullable', 'in:monthly,yearly'],
            'agree' => ['accepted'],
        ], ['agree.accepted' => __('Please tick the box to agree to the Terms of Service and Privacy Policy.')], ['subdomain' => __('address'), 'company' => __('company name')]);

        // Bots: a hidden field people never fill in, and a form sent faster than a person can type.
        try {
            $started = (int) Crypt::decryptString((string) $request->input('started'));
        } catch (Throwable) {
            $started = 0;
        }
        if (filled($request->input('website')) || now()->timestamp - $started < 3) {
            throw ValidationException::withMessages(['company' => __('Please fill in the form again.')]);
        }

        $tenant = app(TenantProvisioner::class)->provision(new NewTenant(
            subdomain: $data['subdomain'], companyName: $data['company'], adminName: $data['name'], adminEmail: $data['email'],
            adminPassword: $data['password'], currency: $data['currency'], locale: app()->getLocale(), chart: $data['chart'],
        ));
        $tenant->forceFill([
            'phone' => $data['phone'], 'signed_up_from' => 'website',
            'legal_agreed_at' => now()->toIso8601String(), 'legal_agreed_ip' => $request->ip(), // Terms/Privacy consent for the record
        ])->save(); // kept in the tenant's data column
        if (($plan = $this->plans()->firstWhere('id', (int) ($data['plan_id'] ?? 0))) !== null) {
            app(PlanChanges::class)->change($tenant, $plan, $data['billing_cycle'] ?? 'monthly');
        }
        $this->tellTheTeam($tenant, $data['phone']);

        return redirect()->route('signup.done', ['customer' => $tenant->id]);
    }

    public function terms(Request $request): View
    {
        $this->locale($request);

        return view('website.legal.terms');
    }

    public function privacy(Request $request): View
    {
        $this->locale($request);

        return view('website.legal.privacy');
    }

    public function done(Request $request, string $customer): View
    {
        $this->locale($request);
        $tenant = Tenant::query()->findOrFail($customer);
        abort_unless($tenant->created_at?->isAfter(now()->subHour()), 404); // only right after signing up

        return view('website.done', ['tenant' => $tenant]);
    }

    /** @return Collection<int, Plan> plans shown on the website */
    private function plans()
    {
        return Plan::query()->where(['is_public' => true, 'is_active' => true])->orderBy('sort')->orderBy('monthly_price')->get();
    }

    private function demoUrl(): ?string
    {
        $subdomain = config('zanix.demo_subdomain');

        return $subdomain && Tenant::query()->whereHas('domains', fn ($q) => $q->where('domain', $subdomain))->exists()
            ? config('zanix.scheme').'://'.$subdomain.'.'.config('zanix.domain').'/demo' : null;
    }

    /** The site's language: ?lang= (remembered), else English. */
    private function locale(Request $request): void
    {
        $lang = $request->query('lang', $request->session()->get('site_locale'));
        if (Language::isEnabled($lang)) {
            $request->session()->put('site_locale', $lang);
            app()->setLocale($lang);
        }
    }

    private function tellTheTeam(Tenant $tenant, string $phone): void
    {
        try {
            $note = Notification::make()->success()->title(__('New signup: :customer', ['customer' => $tenant->name]))
                ->body(__(':address · :phone · trial until :date', ['address' => $tenant->subdomain(), 'phone' => $phone, 'date' => $tenant->trial_ends_at?->toDateString()]))
                ->actions([Action::make('open')->label(__('Customers'))->url(url('/owner/customers'))]);
            OwnerUser::query()->where('is_active', true)->get()->each(fn (OwnerUser $owner) => $note->sendToDatabase($owner));
        } catch (Throwable $e) {
            Log::warning('Could not tell the team about a signup', ['tenant' => $tenant->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<string, array{name: string, help: string}> the charts of accounts a new customer chooses from (the default first) */
    public static function charts(): array
    {
        $help = [
            'iraqi_unified' => __('The Iraqi Unified Accounting System (النظام المحاسبي الموحد), with the official Arabic financial statements. For companies that report to Iraqi tax and audit authorities.'),
            'standard' => __('A short, simple international chart in English. For small businesses that don\'t need the Iraqi official format.'),
        ];

        return collect(ChartOfAccounts::templates())->sortBy(fn ($name, $key) => $key === config('zanix.default_chart') ? 0 : 1)
            ->map(fn ($name, $key) => ['name' => $key === 'iraqi_unified' ? __('Iraqi unified chart') : __('Standard (simple)'), 'help' => $help[$key] ?? $name])->all();
    }
}

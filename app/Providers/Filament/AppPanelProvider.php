<?php

namespace App\Providers\Filament;

use App\Demo\Demo;
use App\Filament\App\Pages\ChooseUsersPage;
use App\Filament\App\Pages\HelpPage;
use App\Filament\App\Pages\PosPage;
use App\Filament\App\Pages\Security\ApiTokensPage;
use App\Filament\App\Pages\Security\ApprovalPinPage;
use App\Filament\App\Pages\Security\MySessions;
use App\Filament\App\Pages\Security\TelegramPage;
use App\Filament\App\Pages\SetupPage;
use App\Filament\App\Pages\VersionPage;
use App\Filament\Auth\Login;
use App\Filament\ZanixPanel;
use App\Http\Controllers\UpdateController;
use App\Http\Middleware\ApplySidebarLayout;
use App\Http\Middleware\BlockSuspendedTenant;
use App\Http\Middleware\DemoRestrictions;
use App\Http\Middleware\EnforceSessionSecurity;
use App\Http\Middleware\RequireTwoFactorByPolicy;
use App\LearningHub\LearningHub;
use App\Livewire\ArrangeSidebar;
use App\Messaging\TelegramBot;
use App\Models\Language;
use App\Setup\SetupWizard;
use App\Tenancy\TenantBanner;
use App\Updates\Releases;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Facades\FilamentAsset;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/** The ERP itself, served on each tenant's subdomain (spec §4.1). */
class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return ZanixPanel::configure($panel)
            ->default()
            ->id('app')
            ->path('')
            ->domain('{subdomain}.'.config('zanix.domain'))
            ->login(Login::class)
            ->profile(isSimple: false)
            // Who must use 2FA is decided per user by RequireTwoFactorByPolicy (spec §4.9).
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()->brandName('Zanix ERP')], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(RequireTwoFactorByPolicy::class)
            ->databaseNotifications()
            ->userMenuItems([
                // Each user picks their own language (spec §4.3).
                Action::make('language')->label(fn () => __('Language: :language', ['language' => Language::enabled()->firstWhere('code', app()->getLocale())?->native_name ?? app()->getLocale()]))
                    ->icon('heroicon-o-language')
                    ->schema([
                        Select::make('locale')->label(fn () => __('Language'))->required()->selectablePlaceholder(false)
                            ->options(fn () => Language::enabled()->pluck('native_name', 'code')->all()),
                    ])
                    ->fillForm(fn () => ['locale' => app()->getLocale()])
                    ->action(function (array $data) {
                        if (Language::isEnabled($data['locale'])) {
                            auth()->user()->update(['locale' => $data['locale']]);
                        }

                        return redirect(request()->header('Referer') ?? Filament::getUrl());
                    }),
                Action::make('telegram')->label(fn () => __('Telegram'))
                    ->icon('heroicon-o-chat-bubble-oval-left-ellipsis')
                    ->visible(fn () => app(TelegramBot::class)->isAvailable()) // shown once the Zanix bot is set up
                    ->url(fn () => TelegramPage::getUrl()),
                Action::make('apiTokens')->label(fn () => __('API tokens'))
                    ->icon('heroicon-o-code-bracket')
                    ->url(fn () => ApiTokensPage::getUrl()),
                Action::make('approvalPin')->label(fn () => __('Approval PIN'))
                    ->icon('heroicon-o-key')
                    ->visible(fn () => ApprovalPinPage::canAccess())
                    ->url(fn () => ApprovalPinPage::getUrl()),
                Action::make('mySessions')->label(fn () => __('Where you\'re signed in'))
                    ->icon('heroicon-o-computer-desktop')
                    ->url(fn () => MySessions::getUrl()),
                // Which version this company runs, and any waiting updates (spec §4.8).
                Action::make('version')->label(fn () => app(Releases::class)->pendingFor(tenant())
                    ? __('Zanix :version · update waiting', ['version' => tenant()->app_version ?: '—'])
                    : __('Zanix :version', ['version' => tenant()->app_version ?: '—']))
                    ->icon('heroicon-o-information-circle')
                    ->visible(fn () => tenant() !== null)
                    ->url(fn () => VersionPage::getUrl()),
            ])
            // Drag the sidebar modules into your own order (spec §4.13).
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn () => auth()->check() ? Blade::render('<div class="zx-arrange-sidebar"><x-filament::link tag="button" color="gray" size="sm" icon="heroicon-o-arrows-up-down" x-on:click="Livewire.dispatch(\'{{ $event }}\')">{{ __(\'Arrange sidebar\') }}</x-filament::link></div>', ['event' => ArrangeSidebar::EVENT]) : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => auth()->check() ? Blade::render('@livewire(\\App\\Livewire\\ArrangeSidebar::class)') : '')
            ->spa()
            // The till loads in full so its script is ready before Alpine starts.
            ->spaUrlExceptions(['*/pos'])
            // The help button on every screen (spec §9.2): opens this screen's Learning Hub page.
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, function () {
                $hub = app(LearningHub::class);
                $path = trim(substr(request()->getPathInfo(), strlen(parse_url(Filament::getUrl() ?? '/', PHP_URL_PATH) ?? '')), '/');
                $slug = str_starts_with($path, 'help/') ? null : $hub->forScreen($path);
                $url = $slug ? HelpPage::urlFor($slug) : HelpPage::urlFor(array_key_first($hub->english()));

                return '<a href="'.e($url).'" class="zx-help-button" title="'.e(__('Help for this screen')).'" aria-label="'.e(__('Help for this screen')).'">?</a>';
            })
            // The shared demo (spec §9.1): say so, and point to a trial of one's own.
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => Demo::active()
                ? '<div class="zx-plan-banner">'.e(__('This is the shared Zanix demo: everyone sees and can change the same company, and it is reset from time to time.')).' <a href="'.e(config('zanix.scheme').'://'.config('zanix.domain').'/signup').'"><strong>'.e(__('Start your own free trial')).'</strong></a></div>' : '')
            // The customer's status (spec §8.1–8.3): trial days left, read-only and why, cancelled and when the data goes.
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => ($note = TenantBanner::text()) ? '<div class="zx-plan-banner">'.e($note).'</div>' : '')
            // A waiting downgrade (spec §8.1): administrators see where to choose who keeps access.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (array $scopes) => ChooseUsersPage::canAccess() && ! in_array(ChooseUsersPage::class, $scopes)
                ? '<div class="zx-plan-banner">'.e(__('Your plan is changing and allows fewer users. Choose who keeps access.')).' <a href="'.e(ChooseUsersPage::getUrl()).'"><strong>'.e(__('Choose now')).'</strong></a></div>' : '')
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => '<link rel="stylesheet" href="'.e(FilamentAsset::getStyleHref('zanix-pos', 'app')).'">'
                .'<script src="'.e(FilamentAsset::getScriptSrc('zanix-pos', 'app')).'"></script>', scopes: PosPage::class)
            // Setup (spec §5.1): an unfinished wizard, or sample data still there.
            ->renderHook(PanelsRenderHook::PAGE_START, fn (array $scopes) => SetupPage::canAccess() && ! in_array(SetupPage::class, $scopes)
                ? '<div class="zx-plan-banner">'.e(SetupWizard::pending() ? __('Your company setup is not finished.') : __('This company still has the sample data from setup.'))
                    .' <a href="'.e(SetupPage::getUrl()).'"><strong>'.e(SetupWizard::pending() ? __('Finish setup') : __('Delete it')).'</strong></a></div>' : '')
            // A published release (spec §4.8): administrators are offered the update.
            ->renderHook(PanelsRenderHook::BODY_END, function () {
                // Not on the version page itself, which shows the same.
                $pending = auth()->user()?->is_admin && tenant() && ! request()->routeIs(VersionPage::getRouteName()) ? app(Releases::class)->pendingFor(tenant()) : null;

                return $pending && session(UpdateController::LATER) !== $pending['release']->version ? view('zanix.update-prompt', $pending)->render() : '';
            })
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->middleware([
                InitializeTenancyBySubdomain::class,
                PreventAccessFromCentralDomains::class,
                BlockSuspendedTenant::class,
            ], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                ApplySidebarLayout::class,
                EnforceSessionSecurity::class,
                DemoRestrictions::class,
            ], isPersistent: true);
    }
}

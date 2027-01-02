<?php

use App\Api\OpenApiBuilder;
use App\Demo\Demo;
use App\Exports\DataExport;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\LabelController;
use App\Http\Controllers\LearnController;
use App\Http\Controllers\Next\Account\ApiTokensController;
use App\Http\Controllers\Next\Account\ApprovalPinController;
use App\Http\Controllers\Next\Account\ProfileController;
use App\Http\Controllers\Next\Account\SessionsController;
use App\Http\Controllers\Next\Account\TelegramController;
use App\Http\Controllers\Next\Account\TwoFactorController;
use App\Http\Controllers\Next\Account\VersionController;
use App\Http\Controllers\Next\Auth\SignInController;
use App\Http\Controllers\Next\ChartOfAccountsController;
use App\Http\Controllers\Next\CustomerNotesController;
use App\Http\Controllers\Next\CustomizeFormController;
use App\Http\Controllers\Next\DeliveryNoteListController;
use App\Http\Controllers\Next\DeliveryNoteOrdersController;
use App\Http\Controllers\Next\DocumentFormController;
use App\Http\Controllers\Next\DocumentListController;
use App\Http\Controllers\Next\DocumentToolsController;
use App\Http\Controllers\Next\HelpController;
use App\Http\Controllers\Next\HomeController;
use App\Http\Controllers\Next\ItemVariantsController;
use App\Http\Controllers\Next\NotificationsController;
use App\Http\Controllers\Next\OldAddress;
use App\Http\Controllers\Next\Owner\BackupsController as OwnerBackupsController;
use App\Http\Controllers\Next\Owner\CustomersController as OwnerCustomersController;
use App\Http\Controllers\Next\Owner\DemoController as OwnerDemoController;
use App\Http\Controllers\Next\Owner\HomeController as OwnerHomeController;
use App\Http\Controllers\Next\Owner\LearningHubController as OwnerLearningHubController;
use App\Http\Controllers\Next\Owner\NumberWordsController as OwnerNumberWordsController;
use App\Http\Controllers\Next\Owner\PaymentsController as OwnerPaymentsController;
use App\Http\Controllers\Next\Owner\PlansController as OwnerPlansController;
use App\Http\Controllers\Next\Owner\ReleasesController as OwnerReleasesController;
use App\Http\Controllers\Next\Owner\StaffController as OwnerStaffController;
use App\Http\Controllers\Next\Owner\TranslationsController as OwnerTranslationsController;
use App\Http\Controllers\Next\PipelineController;
use App\Http\Controllers\Next\Portal\InvoicesController as PortalInvoicesController;
use App\Http\Controllers\Next\Portal\SignInController as PortalSignInController;
use App\Http\Controllers\Next\PortalUsersController;
use App\Http\Controllers\Next\PosController as NextPosController;
use App\Http\Controllers\Next\PosHoldsController;
use App\Http\Controllers\Next\QuotationListController;
use App\Http\Controllers\Next\ReportScreenController;
use App\Http\Controllers\Next\SalesInvoiceItemsController;
use App\Http\Controllers\Next\SalesInvoiceListController;
use App\Http\Controllers\Next\SalesOrderListController;
use App\Http\Controllers\Next\SalesReturnInvoicesController;
use App\Http\Controllers\Next\SalesReturnListController;
use App\Http\Controllers\Next\Settings\ChooseUsersController;
use App\Http\Controllers\Next\Settings\DataExportController;
use App\Http\Controllers\Next\Settings\EmailSettingsController;
use App\Http\Controllers\Next\Settings\FormLabelsController;
use App\Http\Controllers\Next\Settings\NamingSeriesController;
use App\Http\Controllers\Next\Settings\PrintFormatsController;
use App\Http\Controllers\Next\Settings\RolesController;
use App\Http\Controllers\Next\Settings\SecurityLogController;
use App\Http\Controllers\Next\Settings\SecuritySettingsController;
use App\Http\Controllers\Next\Settings\StorageController;
use App\Http\Controllers\Next\Settings\UsersController;
use App\Http\Controllers\Next\Settings\WebhooksController;
use App\Http\Controllers\Next\SetupController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\WebsiteController;
use App\Http\Middleware\ActivePortalUser;
use App\Http\Middleware\AdministratorsOnly;
use App\Http\Middleware\BlockSuspendedTenant;
use App\Http\Middleware\DemoRestrictions;
use App\Http\Middleware\EnforceSessionSecurity;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireOwnerTwoFactor;
use App\Http\Middleware\RequireTwoFactorByPolicy;
use App\Http\Middleware\SetLocale;
use App\Models\Language;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

// Main domain only: the public website.
Route::domain(config('zanix.domain'))->group(function () {
    // The public website (spec §9.1): what Zanix does, plans and prices, and the signup.
    Route::get('/', [WebsiteController::class, 'home'])->name('home');
    Route::get('/signup', [WebsiteController::class, 'signup'])->name('signup');
    Route::post('/signup', [WebsiteController::class, 'register'])->middleware('throttle:5,60')->name('signup.store');
    Route::get('/signup/ready/{customer}', [WebsiteController::class, 'done'])->name('signup.done');

    // Legal (spec §9.1): the people signing up tick a box to agree.
    Route::get('/terms', [WebsiteController::class, 'terms'])->name('terms');
    Route::get('/privacy', [WebsiteController::class, 'privacy'])->name('privacy');

    // The Learning Hub on the public website (spec §9.2), from the same pages as inside Zanix.
    Route::get('/learn', LearnController::class)->name('learn');
    Route::get('/learn/{page}', LearnController::class)->where('page', '[a-z0-9-]+')->name('learn.page');

    // Messages to the Zanix Telegram bot (spec §4.7); no CSRF, verified by Telegram's secret token.
    Route::post('/telegram/webhook', TelegramWebhookController::class)
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('zanix.telegram.webhook');
});

// The POS till's service worker (spec §6.4: offline mode): keeps the till page and its files for when the internet is down.
Route::domain('{subdomain}.'.config('zanix.domain'))->get('/pos-sw.js', fn () => response(file_get_contents(resource_path('zanix/pos-sw.js')), 200, [
    'Content-Type' => 'application/javascript', 'Service-Worker-Allowed' => '/', 'Cache-Control' => 'no-cache',
]))->name('zanix.pos.sw');

// "Try demo" (spec §9.1): one click signs the visitor in to the shared demo company as its demo user.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class])
    ->get('/demo', function () {
        abort_unless(Demo::active(), 404);
        $user = User::query()->where(['email' => Demo::EMAIL, 'is_active' => true])->firstOrFail();
        Auth::guard('web')->login($user);
        request()->session()->regenerate();

        return redirect('/');
    })->middleware('throttle:30,1')->name('zanix.demo');

// Customer portal (spec §6.3): the invite link, and invoice PDFs for signed-in portal users.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, SetLocale::class])
    ->prefix('portal')
    ->group(function () {
        Route::get('/invite/{token}', [PortalController::class, 'invite'])->name('zanix.portal.invite');
        Route::post('/invite/{token}', [PortalController::class, 'acceptInvite'])->middleware('throttle:10,1');
        Route::get('/invoices/{id}/pdf', [PortalController::class, 'invoice'])->whereNumber('id')->middleware(['auth:portal', ActivePortalUser::class])->name('zanix.portal.invoice');
        Route::redirect('/login', '/next/portal/login');
    });

// The customer portal's React screens (spec §3, §6.3): its own sign-in and guard, never the staff's.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, SetLocale::class, HandleInertiaRequests::class])
    ->prefix('next/portal')
    ->group(function () {
        Route::get('/login', [PortalSignInController::class, 'show'])->name('zanix.next.portal.login');
        Route::post('/login', [PortalSignInController::class, 'store'])->middleware('throttle:10,1');
        Route::middleware(['auth:portal', ActivePortalUser::class])->group(function () {
            Route::get('/', [PortalInvoicesController::class, 'index'])->name('zanix.next.portal');
            Route::post('/logout', [PortalSignInController::class, 'destroy'])->name('zanix.next.portal.logout');
        });
    });

// The owner portal's React screens (spec §3, §8) on the main domain, for Zanix staff (guard "owner").
Route::domain(config('zanix.domain'))
    ->middleware(['web', SetLocale::class, HandleInertiaRequests::class])
    ->prefix('next/'.config('zanix.owner_path'))
    ->group(function () {
        Route::controller(SignInController::class)->group(function () {
            Route::get('/login', 'show')->name('zanix.owner.login');
            Route::post('/login', 'store')->middleware('throttle:10,1');
            Route::get('/login/code', 'code')->name('zanix.owner.login.code');
            Route::post('/login/code', 'verify')->middleware('throttle:10,1');
        });
        Route::middleware(['auth:owner', AuthenticateSession::class, RequireOwnerTwoFactor::class])->group(function () {
            Route::post('/logout', [SignInController::class, 'destroy'])->name('zanix.owner.logout');
            Route::get('/profile', [ProfileController::class, 'show'])->name('zanix.owner.profile');
            Route::post('/notifications/read', [NotificationsController::class, 'read'])->name('zanix.owner.notifications.read');
            Route::delete('/notifications', [NotificationsController::class, 'clear'])->name('zanix.owner.notifications.clear');
            Route::put('/profile', [ProfileController::class, 'update'])->middleware('throttle:10,1')->name('zanix.owner.profile.update');
            Route::controller(TwoFactorController::class)->group(function () {
                Route::get('/profile/two-factor', 'show')->name('zanix.owner.two-factor');
                Route::post('/profile/two-factor', 'enable')->middleware('throttle:10,1')->name('zanix.owner.two-factor.enable');
                Route::delete('/profile/two-factor', 'disable')->middleware('throttle:10,1')->name('zanix.owner.two-factor.disable');
                Route::post('/profile/two-factor/recovery-codes', 'recoveryCodes')->middleware('throttle:10,1')->name('zanix.owner.two-factor.recovery-codes');
            });

            Route::get('/', [OwnerHomeController::class, 'show'])->name('zanix.owner.home');

            Route::controller(OwnerCustomersController::class)->prefix('customers')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.customers');
                Route::post('/', 'store')->name('zanix.owner.customers.store');
                Route::post('/{id}/plan', 'plan')->whereUuid('id')->name('zanix.owner.customers.plan');
                Route::post('/{id}/extend-trial', 'extendTrial')->whereUuid('id')->name('zanix.owner.customers.extend-trial');
                Route::post('/{id}/payment', 'payment')->whereUuid('id')->name('zanix.owner.customers.payment');
                Route::post('/{id}/update', 'update')->whereUuid('id')->name('zanix.owner.customers.update');
                Route::post('/{id}/suspend', 'suspend')->whereUuid('id')->name('zanix.owner.customers.suspend');
                Route::post('/{id}/resume', 'resume')->whereUuid('id')->name('zanix.owner.customers.resume');
                Route::post('/{id}/cancel', 'cancel')->whereUuid('id')->name('zanix.owner.customers.cancel');
                Route::post('/{id}/undo-cancel', 'undoCancel')->whereUuid('id')->name('zanix.owner.customers.undo-cancel');
                Route::delete('/{id}', 'destroy')->whereUuid('id')->name('zanix.owner.customers.destroy');
            });

            Route::controller(OwnerPlansController::class)->prefix('plans')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.plans');
                Route::get('/create', 'create')->name('zanix.owner.plans.create');
                Route::post('/', 'store')->name('zanix.owner.plans.store');
                Route::get('/{id}/edit', 'edit')->whereNumber('id')->name('zanix.owner.plans.edit');
                Route::put('/{id}', 'update')->whereNumber('id')->name('zanix.owner.plans.update');
            });

            Route::controller(OwnerPaymentsController::class)->prefix('payments')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.payments');
                Route::post('/{id}/void', 'void')->whereNumber('id')->name('zanix.owner.payments.void');
            });

            Route::controller(OwnerBackupsController::class)->prefix('backups')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.backups');
                Route::get('/{id}/download', 'download')->whereNumber('id')->name('zanix.owner.backups.download');
            });

            Route::controller(OwnerReleasesController::class)->prefix('releases')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.releases');
                Route::get('/{id}/edit', 'edit')->whereNumber('id')->name('zanix.owner.releases.edit');
                Route::put('/{id}', 'update')->whereNumber('id')->name('zanix.owner.releases.update');
                Route::post('/{id}/publish', 'publish')->whereNumber('id')->name('zanix.owner.releases.publish');
                Route::post('/{id}/unpublish', 'unpublish')->whereNumber('id')->name('zanix.owner.releases.unpublish');
            });

            Route::controller(OwnerStaffController::class)->prefix('staff')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.staff');
                Route::get('/create', 'create')->name('zanix.owner.staff.create');
                Route::post('/', 'store')->name('zanix.owner.staff.store');
                Route::get('/{id}/edit', 'edit')->whereNumber('id')->name('zanix.owner.staff.edit');
                Route::put('/{id}', 'update')->whereNumber('id')->name('zanix.owner.staff.update');
            });

            Route::controller(OwnerDemoController::class)->prefix('demo')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.demo');
                Route::post('/reset', 'reset')->name('zanix.owner.demo.reset');
            });

            Route::controller(OwnerLearningHubController::class)->prefix('learning-hub')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.learning-hub');
                Route::get('/{slug}/{locale}', 'edit')->where(['slug' => '[a-z0-9-]+', 'locale' => '[a-z_]+'])->name('zanix.owner.learning-hub.edit');
                Route::put('/{slug}/{locale}', 'update')->where(['slug' => '[a-z0-9-]+', 'locale' => '[a-z_]+'])->name('zanix.owner.learning-hub.update');
            });

            Route::controller(OwnerTranslationsController::class)->prefix('translations')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.translations');
                Route::put('/{id}', 'update')->whereNumber('id')->name('zanix.owner.translations.update');
            });

            Route::controller(OwnerNumberWordsController::class)->prefix('number-words')->group(function () {
                Route::get('/', 'index')->name('zanix.owner.number-words');
                Route::post('/preview', 'preview')->name('zanix.owner.number-words.preview');
                Route::put('/{locale}', 'update')->where('locale', '[a-z_]+')->name('zanix.owner.number-words.update');
            });
        });
    });

// The owner portal's old addresses for these screens, from bookmarks and old links.
Route::domain(config('zanix.domain'))->middleware('web')->prefix(config('zanix.owner_path'))->group(function () {
    Route::redirect('/login', '/next/'.config('zanix.owner_path').'/login');
    Route::redirect('/profile', '/next/'.config('zanix.owner_path').'/profile');
    Route::redirect('/multi-factor-authentication/set-up', '/next/'.config('zanix.owner_path').'/profile/two-factor');
});

// Signing in to the ERP (spec §4.9): the password, then the authenticator code for people who use two-factor.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, SetLocale::class, HandleInertiaRequests::class])
    ->group(function () {
        Route::controller(SignInController::class)->prefix('next')->group(function () {
            Route::get('/login', 'show')->name('zanix.next.login');
            Route::post('/login', 'store')->middleware('throttle:10,1');
            Route::get('/login/code', 'code')->name('zanix.next.login.code');
            Route::post('/login/code', 'verify')->middleware('throttle:10,1');
        });
        // The old addresses of these screens, from bookmarks and old links.
        Route::redirect('/login', '/next/login');
        Route::redirect('/profile', '/next/profile');
        Route::redirect('/multi-factor-authentication/set-up', '/next/profile/two-factor');
    });

// The ERP's React screens (spec §3), for signed-in users, with the session and security checks.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class,
        'auth:web', AuthenticateSession::class, EnforceSessionSecurity::class, RequireTwoFactorByPolicy::class, DemoRestrictions::class, SetLocale::class, HandleInertiaRequests::class])
    ->prefix('next')
    ->group(function () {
        Route::controller(HomeController::class)->group(function () {
            Route::get('/', 'home')->name('zanix.next.home');
            Route::post('/dashboard', 'arrange')->name('zanix.next.dashboard.arrange');
            Route::delete('/dashboard', 'resetDashboard')->name('zanix.next.dashboard.reset');
            Route::get('/desktop', 'desktop')->name('zanix.next.desktop');
            Route::post('/desktop', 'saveDesktop')->name('zanix.next.desktop.save');
            Route::delete('/desktop', 'resetDesktop')->name('zanix.next.desktop.reset');
            Route::get('/cash-forecast', 'forecast')->name('zanix.next.cash-forecast');
            Route::post('/cash-forecast/safe-level', 'safeLevel')->name('zanix.next.cash-forecast.safe-level');
            Route::get('/search', 'search')->name('zanix.next.search');
        });
        Route::post('/language', function (Request $request) {
            $data = $request->validate(['locale' => ['required', 'string', Rule::in(Language::enabled()->pluck('code')->all())]],
                ['locale.*' => __('Choose one of the languages this company uses.')]);
            $request->user()->update(['locale' => $data['locale']]);

            return back();
        })->name('zanix.next.language');

        Route::get('/accounting/chart-of-accounts', ChartOfAccountsController::class)->name('zanix.next.chart-of-accounts');
        Route::get('/crm/pipeline', [PipelineController::class, 'show'])->name('zanix.next.pipeline');
        Route::get('/items/{id}/variants', [ItemVariantsController::class, 'show'])->whereNumber('id')->name('zanix.next.items.variants');
        Route::post('/items/{id}/variants', [ItemVariantsController::class, 'store'])->whereNumber('id')->name('zanix.next.items.variants.store');
        Route::post('/items/{id}/variants/prices', [ItemVariantsController::class, 'price'])->whereNumber('id')->name('zanix.next.items.variants.price');
        Route::put('/items/{id}/variants/{variant}/prices', [ItemVariantsController::class, 'prices'])->whereNumber(['id', 'variant'])->name('zanix.next.items.variants.prices');
        Route::delete('/items/{id}/variants/{variant}', [ItemVariantsController::class, 'destroy'])->whereNumber(['id', 'variant'])->name('zanix.next.items.variants.destroy');
        Route::post('/items/{id}/variants/{variant}/disable', [ItemVariantsController::class, 'disable'])->whereNumber(['id', 'variant'])->name('zanix.next.items.variants.disable');
        Route::post('/crm/pipeline/{id}/move', [PipelineController::class, 'move'])->whereNumber('id')->name('zanix.next.pipeline.move');

        Route::get('/portal-users', [PortalUsersController::class, 'index'])->name('zanix.next.portal-users');
        Route::post('/portal-users/{id}/resend', [PortalUsersController::class, 'resend'])->whereNumber('id')->name('zanix.next.portal-users.resend');
        Route::post('/portal-users/{id}/toggle', [PortalUsersController::class, 'toggle'])->whereNumber('id')->name('zanix.next.portal-users.toggle');

        // Your own account: devices, API, approval PIN, Telegram (spec §4.7, §4.9, §4.13, §6.3); the version (spec §4.8).
        Route::post('/notifications/read', [NotificationsController::class, 'read'])->name('zanix.next.notifications.read');
        Route::delete('/notifications', [NotificationsController::class, 'clear'])->name('zanix.next.notifications.clear');

        Route::controller(SessionsController::class)->group(function () {
            Route::get('/my-sessions', 'mine')->name('zanix.next.my-sessions');
            Route::delete('/my-sessions', 'signOutOthers')->name('zanix.next.my-sessions.others');
            Route::delete('/my-sessions/{id}', 'signOut')->whereNumber('id')->name('zanix.next.my-sessions.sign-out');
            Route::get('/device-limit', 'limit')->name('zanix.next.device-limit');
            Route::delete('/device-limit/{id}', 'freeSlot')->whereNumber('id')->name('zanix.next.device-limit.sign-out');
        });
        Route::get('/profile', [ProfileController::class, 'show'])->name('zanix.next.profile');
        Route::put('/profile', [ProfileController::class, 'update'])->middleware('throttle:10,1')->name('zanix.next.profile.update');
        Route::controller(TwoFactorController::class)->group(function () {
            Route::get('/profile/two-factor', 'show')->name('zanix.next.two-factor');
            Route::post('/profile/two-factor', 'enable')->middleware('throttle:10,1')->name('zanix.next.two-factor.enable');
            Route::delete('/profile/two-factor', 'disable')->middleware('throttle:10,1')->name('zanix.next.two-factor.disable');
            Route::post('/profile/two-factor/recovery-codes', 'recoveryCodes')->middleware('throttle:10,1')->name('zanix.next.two-factor.recovery-codes');
        });
        Route::post('/logout', [SignInController::class, 'destroy'])->name('zanix.next.logout');
        Route::controller(ApiTokensController::class)->group(function () {
            Route::get('/api-tokens', 'index')->name('zanix.next.api-tokens');
            Route::post('/api-tokens', 'create')->name('zanix.next.api-tokens.create');
            Route::delete('/api-tokens/{id}', 'revoke')->whereNumber('id')->name('zanix.next.api-tokens.revoke');
            Route::get('/api-docs', 'docs')->name('zanix.next.api-docs');
        });
        Route::get('/approval-pin', [ApprovalPinController::class, 'show'])->name('zanix.next.approval-pin');
        Route::post('/approval-pin', [ApprovalPinController::class, 'save'])->name('zanix.next.approval-pin.save');
        Route::get('/telegram', [TelegramController::class, 'show'])->name('zanix.next.telegram');
        Route::post('/telegram', [TelegramController::class, 'connect'])->name('zanix.next.telegram.connect');
        Route::delete('/telegram', [TelegramController::class, 'disconnect'])->name('zanix.next.telegram.disconnect');
        Route::get('/zanix-version', [VersionController::class, 'show'])->name('zanix.next.version');
        Route::post('/zanix-version/check', [VersionController::class, 'check'])->name('zanix.next.version.check');

        // Setup after signup, then deleting the sample data (spec §5.1).
        Route::controller(SetupController::class)->group(function () {
            Route::get('/setup', 'show')->name('zanix.next.setup');
            Route::post('/setup', 'finish')->name('zanix.next.setup.finish');
            Route::post('/setup/owners', 'checkOwners')->name('zanix.next.setup.owners');
            Route::delete('/setup/sample-data', 'deleteSample')->name('zanix.next.setup.sample');
        });

        // The POS till and the offline sales a manager reviews (spec §6.4).
        Route::get('/pos', [NextPosController::class, 'show'])->name('zanix.next.pos');
        Route::post('/pos', [NextPosController::class, 'open'])->name('zanix.next.pos.open');
        Route::get('/pos-held-sales', [PosHoldsController::class, 'index'])->name('zanix.next.pos-holds');
        Route::post('/pos-held-sales/{id}/retry', [PosHoldsController::class, 'retry'])->whereNumber('id')->name('zanix.next.pos-holds.retry');
        Route::post('/pos-held-sales/{id}/resolve', [PosHoldsController::class, 'resolve'])->whereNumber('id')->name('zanix.next.pos-holds.resolve');

        // The Learning Hub page behind the help button (spec §9.2).
        Route::get('/help/{page}', [HelpController::class, 'show'])->where('page', '[a-z0-9-]+')->name('zanix.next.help');

        // Customize form: custom fields, order, required, hidden, company defaults (spec §4.2).
        Route::prefix('customize-form/{doctype}')->middleware(AdministratorsOnly::class)->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
            ->controller(CustomizeFormController::class)->name('zanix.next.customize-form')->group(function () {
                Route::get('/', 'show');
                Route::post('/fields', 'add')->name('.add');
                Route::put('/fields/{id}', 'update')->name('.update');
                Route::delete('/fields/{id}', 'remove')->name('.remove');
                Route::post('/fields/{id}/restore', 'restore')->name('.restore');
                Route::post('/order', 'reorder')->name('.reorder');
                Route::put('/defaults', 'companyDefaults')->name('.defaults');
            });

        // Settings only administrators use (spec §4.11).
        Route::prefix('settings')->middleware(AdministratorsOnly::class)->name('zanix.next.settings.')->group(function () {
            Route::get('/form-labels', [FormLabelsController::class, 'index'])->name('form-labels');
            Route::put('/form-labels/{id}', [FormLabelsController::class, 'update'])->whereNumber('id')->name('form-labels.update');
            Route::controller(UsersController::class)->group(function () {
                Route::get('/users', 'index')->name('users');
                Route::get('/users/create', 'create')->name('users.create');
                Route::post('/users', 'store')->name('users.store');
                Route::get('/users/options/{doctype}', 'options')->name('users.options');
                Route::get('/users/{id}/edit', 'edit')->whereNumber('id')->name('users.edit');
                Route::put('/users/{id}', 'update')->whereNumber('id')->name('users.update');
            });
            Route::controller(RolesController::class)->group(function () {
                Route::get('/roles', 'index')->name('roles');
                Route::get('/roles/create', 'create')->name('roles.create');
                Route::post('/roles', 'store')->name('roles.store');
                Route::get('/roles/{id}/edit', 'edit')->whereNumber('id')->name('roles.edit');
                Route::put('/roles/{id}', 'update')->whereNumber('id')->name('roles.update');
                Route::delete('/roles/{id}', 'destroy')->whereNumber('id')->name('roles.destroy');
            });
            Route::controller(NamingSeriesController::class)->group(function () {
                Route::get('/naming-series', 'index')->name('naming-series');
                Route::get('/naming-series/example', 'example')->name('naming-series.example');
                Route::post('/naming-series', 'store')->name('naming-series.store');
                Route::put('/naming-series/{id}', 'update')->whereNumber('id')->name('naming-series.update');
                Route::delete('/naming-series/{id}', 'destroy')->whereNumber('id')->name('naming-series.destroy');
            });
            Route::controller(PrintFormatsController::class)->group(function () {
                Route::get('/print-formats', 'index')->name('print-formats');
                Route::get('/print-formats/create', 'create')->name('print-formats.create');
                Route::post('/print-formats', 'store')->name('print-formats.store');
                Route::get('/print-formats/{id}/edit', 'edit')->whereNumber('id')->name('print-formats.edit');
                Route::put('/print-formats/{id}', 'update')->whereNumber('id')->name('print-formats.update');
                Route::delete('/print-formats/{id}', 'destroy')->whereNumber('id')->name('print-formats.destroy');
            });
            Route::controller(WebhooksController::class)->group(function () {
                Route::get('/webhooks', 'index')->name('webhooks');
                Route::get('/webhooks/create', 'create')->name('webhooks.create');
                Route::post('/webhooks', 'store')->name('webhooks.store');
                Route::get('/webhooks/{id}/edit', 'edit')->whereNumber('id')->name('webhooks.edit');
                Route::put('/webhooks/{id}', 'update')->whereNumber('id')->name('webhooks.update');
                Route::delete('/webhooks/{id}', 'destroy')->whereNumber('id')->name('webhooks.destroy');
                Route::post('/webhooks/{id}/test', 'test')->whereNumber('id')->name('webhooks.test');
                Route::post('/webhooks/{id}/deliveries/{delivery}/retry', 'retry')->whereNumber(['id', 'delivery'])->name('webhooks.retry');
            });
            Route::get('/security-log', SecurityLogController::class)->name('security-log');
            Route::get('/email', [EmailSettingsController::class, 'show'])->name('email');
            Route::put('/email', [EmailSettingsController::class, 'save'])->name('email.save');
            Route::post('/email/test', [EmailSettingsController::class, 'test'])->name('email.test');
            Route::get('/security', [SecuritySettingsController::class, 'show'])->name('security');
            Route::put('/security', [SecuritySettingsController::class, 'save'])->name('security.save');
            Route::get('/storage', [StorageController::class, 'index'])->name('storage');
            Route::delete('/storage/{id}', [StorageController::class, 'remove'])->whereNumber('id')->name('storage.remove');
            Route::get('/export', [DataExportController::class, 'show'])->name('export');
            Route::post('/export', [DataExportController::class, 'prepare'])->name('export.prepare');
            Route::get('/plan-users', [ChooseUsersController::class, 'show'])->name('plan-users');
            Route::post('/plan-users', [ChooseUsersController::class, 'save'])->name('plan-users.save');
        });

        Route::get('/reports/{report}', [ReportScreenController::class, 'show'])->name('zanix.next.reports.show');
        Route::get('/reports/{report}/options/{field}', [ReportScreenController::class, 'options'])->name('zanix.next.reports.options');
        Route::get('/reports/{report}/export/{format}', [ReportScreenController::class, 'export'])->name('zanix.next.reports.export');

        // The lists of the sales documents with a design of their own (spec §6.3).
        foreach (['quotation' => QuotationListController::class, 'sales_order' => SalesOrderListController::class, 'delivery_note' => DeliveryNoteListController::class, 'sales_invoice' => SalesInvoiceListController::class, 'sales_return' => SalesReturnListController::class] as $type => $controller) {
            Route::controller($controller)->prefix('/d/'.$type)->name('zanix.next.'.str_replace('_', '-', $type).'.')->group(function () {
                Route::get('/', 'index')->name('list');
                Route::get('/export', 'export')->name('export');
                Route::post('/columns', 'columns')->name('columns');
            });
        }
        Route::get('/d/{doctype}', [DocumentListController::class, 'index'])->where('doctype', '[a-z0-9_]+')->name('zanix.next.documents.list');
        Route::get('/d/{doctype}/options/{field}', [DocumentListController::class, 'options'])->where('doctype', '[a-z0-9_]+')->name('zanix.next.documents.options');

        // The search boxes of those forms: items with their stock and price, the orders to deliver, and the invoices a return can be for.
        Route::get('/d/quotation/items', SalesInvoiceItemsController::class)->name('zanix.next.quotation.items');
        Route::get('/d/sales_order/items', SalesInvoiceItemsController::class)->name('zanix.next.sales-order.items');
        Route::get('/d/delivery_note/items', SalesInvoiceItemsController::class)->name('zanix.next.delivery-note.items');
        Route::get('/d/delivery_note/orders', [DeliveryNoteOrdersController::class, 'index'])->name('zanix.next.delivery-note.orders');
        Route::get('/d/delivery_note/orders/{order}', [DeliveryNoteOrdersController::class, 'show'])->whereNumber('order')->name('zanix.next.delivery-note.order');
        Route::get('/d/sales_invoice/items', SalesInvoiceItemsController::class)->name('zanix.next.sales-invoice.items');
        Route::get('/d/sales_return/items', SalesInvoiceItemsController::class)->name('zanix.next.sales-return.items');
        Route::get('/d/sales_return/invoices', SalesReturnInvoicesController::class)->name('zanix.next.sales-return.invoices');
        // One form for every doc type (spec §4.2); every write goes through DocumentService.
        Route::controller(DocumentFormController::class)->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])->group(function () {
            Route::get('/d/{doctype}/new', 'create')->name('zanix.next.documents.create');
            Route::post('/d/{doctype}', 'store')->name('zanix.next.documents.store');
            Route::get('/d/{doctype}/links', 'linksAhead')->name('zanix.next.documents.links-ahead');
            Route::get('/d/{doctype}/links/{field}', 'links')->name('zanix.next.documents.links');
            Route::get('/d/{doctype}/fetch/{field}', 'fetched')->name('zanix.next.documents.fetch');
            Route::post('/d/{doctype}/calculate', 'calculate')->name('zanix.next.documents.calculate');
            Route::post('/d/{doctype}/tables/{table}/{name}', 'tableAction')->where(['table' => '[a-z0-9_]+', 'name' => '[A-Za-z0-9_]+'])->name('zanix.next.documents.table-action');
            Route::get('/d/{doctype}/{id}', 'show')->name('zanix.next.documents.show');
            Route::put('/d/{doctype}/{id}', 'update')->name('zanix.next.documents.update');
            Route::delete('/d/{doctype}/{id}', 'destroy')->name('zanix.next.documents.destroy');
            Route::post('/d/{doctype}/{id}/{step}', 'lifecycle')->where('step', 'submit|cancel|amend')->name('zanix.next.documents.lifecycle');
            Route::post('/d/{doctype}/{id}/actions/{name}', 'action')->name('zanix.next.documents.action');
            Route::get('/d/{doctype}/{id}/actions/{name}/options/{field}', 'actionOptions')->name('zanix.next.documents.action-options');
        });
        Route::controller(CustomerNotesController::class)->prefix('/d/customer/{id}')->where(['id' => '[0-9]+', 'note' => '[0-9]+', 'detail' => '[0-9]+'])->name('zanix.next.customer-notes.')->group(function () {
            Route::post('/notes/{note?}', 'saveNote')->name('save');
            Route::post('/notes/{note}/pin', 'pinNote')->name('pin');
            Route::delete('/notes/{note}', 'deleteNote')->name('delete');
            Route::post('/private/{detail?}', 'savePrivate')->name('private.save');
            Route::post('/private/{detail}/reveal', 'reveal')->name('private.reveal');
            Route::delete('/private/{detail}', 'deletePrivate')->name('private.delete');
        });
        Route::controller(DocumentToolsController::class)->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+', 'attachment' => '[0-9]+'])->group(function () {
            Route::get('/d/{doctype}/my-form', 'myFormPage')->name('zanix.next.documents.my-form-page');
            Route::post('/d/{doctype}/my-form', 'myForm')->name('zanix.next.documents.my-form');
            Route::post('/d/{doctype}/{id}/attachments', 'attach')->name('zanix.next.documents.attach');
            Route::delete('/d/{doctype}/{id}/attachments/{attachment}', 'detach')->name('zanix.next.documents.detach');
            Route::post('/d/{doctype}/{id}/attachments/{attachment}/use', 'useAttachment')->name('zanix.next.documents.use-attachment');
            Route::post('/d/{doctype}/{id}/image', 'image')->name('zanix.next.documents.image');
            Route::delete('/d/{doctype}/{id}/image', 'removeImage')->name('zanix.next.documents.remove-image');
            Route::post('/d/{doctype}/{id}/print-images', 'printImages')->name('zanix.next.documents.print-images');
            Route::post('/d/{doctype}/{id}/email', 'email')->name('zanix.next.documents.email');
            Route::post('/d/{doctype}/{id}/whatsapp', 'whatsapp')->name('zanix.next.documents.whatsapp');
        });
    });

// Tenant subdomains: small endpoints outside the screens.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, 'auth:web', EnforceSessionSecurity::class, SetLocale::class])
    ->group(function () {
        // Sent by the browser while the user is active (typing doesn't call the server),
        // so idle sign-out only happens when the person is really away (spec §4.9).
        Route::post('/zx/heartbeat', fn () => response()->noContent())->name('zanix.heartbeat');

        // A published release (spec §4.8): an administrator updates now, or is asked again next sign-in.
        Route::post('/zx/update', [UpdateController::class, 'start'])->name('zanix.update');
        Route::post('/zx/update/later', [UpdateController::class, 'later'])->name('zanix.update.later');

        // Download an attachment (spec §4.13).
        Route::get('/attachments/{attachment}', AttachmentController::class)
            ->whereNumber('attachment')
            ->name('zanix.attachment');

        // This company's OpenAPI description, for the docs page (signed-in users).
        Route::get('/api-docs/openapi.json', fn (Request $request) => response()->json(app(OpenApiBuilder::class)->build($request->user())))
            ->name('zanix.openapi');

        // Print view or PDF of any document, in any enabled language (spec §4.6).
        Route::get('/print/{doctype}/{id}', PrintController::class)
            ->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
            ->name('zanix.print');

        // A full data export (spec §8.3), for administrators.
        Route::get('/exports/{file}', function (string $subdomain, string $file) {
            abort_unless(auth()->user()?->is_admin, 403);
            $disk = Storage::disk(DataExport::DISK);
            abort_unless($disk->exists('exports/'.$file), 404);

            return $disk->download('exports/'.$file);
        })->where('file', 'zanix-export-\d{8}-\d{6}\.zip')->name('zanix.export.download');

        // Barcode labels for items (spec §6.2).
        Route::get('/labels', LabelController::class)->name('zanix.labels');

        // The POS screen's calls (spec §6.4).
        Route::prefix('pos-api')->group(function () {
            Route::get('/customers', [PosController::class, 'customers'])->name('zanix.pos.customers');
            Route::get('/catalogue/{profile}', [PosController::class, 'catalogue'])->whereNumber('profile')->name('zanix.pos.catalogue');
            Route::post('/shifts/{shift}/quote', [PosController::class, 'quote'])->whereNumber('shift')->name('zanix.pos.quote');
            Route::post('/shifts/{shift}/offline', [PosController::class, 'offline'])->whereNumber('shift')->name('zanix.pos.offline');
            Route::post('/shifts/{shift}/checkout', [PosController::class, 'checkout'])->whereNumber('shift')->name('zanix.pos.checkout');
            Route::get('/shifts/{shift}/price/{item}', [PosController::class, 'price'])->whereNumber(['shift', 'item'])->name('zanix.pos.price');
            Route::get('/shifts/{shift}/sale', [PosController::class, 'sale'])->whereNumber('shift')->name('zanix.pos.sale');
            Route::post('/shifts/{shift}/refund', [PosController::class, 'refund'])->whereNumber('shift')->name('zanix.pos.refund');
            Route::post('/shifts/{shift}/refund-quote', [PosController::class, 'refundQuote'])->whereNumber('shift')->name('zanix.pos.refund-quote');
            Route::get('/receipt/{invoice}', [PosController::class, 'receipt'])->whereNumber('invoice')->name('zanix.pos.receipt');
        });
    });

/*
 * The addresses of the old screens (before React), from bookmarks, saved shortcuts
 * and old notifications (spec §3): each leads to its React screen with the
 * query kept. Most are the same path under /next; the customer portal's
 * invoices moved to /next/portal. Only these paths, so a mistyped address is
 * still "not found"; signing in happens on the React screen.
 */
$oldErp = implode('|', [
    'desktop', 'setup', 'pos', 'pos-held-sales', 'portal-users', 'help/[^/]+', 'reports/[^/]+', 'customize-form/[^/]+',
    'accounting/chart-of-accounts', 'crm/pipeline',
    'my-sessions', 'device-limit', 'api-tokens', 'api-docs', 'approval-pin', 'telegram', 'zanix-version',
    'd/[a-z0-9_]+', 'd/[a-z0-9_]+/new', 'd/[a-z0-9_]+/[0-9]+',
    'settings/(?:email|export|form-labels|plan-users|security|storage)',
    'settings/(?:naming-series|print-formats|roles|security-log|users|webhooks)(?:/.*)?',
]);
Route::domain('{subdomain}.'.config('zanix.domain'))->group(function () use ($oldErp) {
    // The home page was the company's address itself.
    Route::get('/{old?}', OldAddress::class)->where('old', "(?:{$oldErp})")->name('zanix.old.app');
    Route::get('/portal/{old?}', OldAddress::class)->where('old', 'my-invoices')->defaults('to', '/next/portal')->name('zanix.old.portal');
});
Route::domain(config('zanix.domain'))->prefix(config('zanix.owner_path'))->group(function () {
    Route::get('/{old?}', OldAddress::class)
        ->where('old', '(?:(?:customers|plans|payments|backups|releases|staff)(?:/.*)?|demo|learning-hub|translations|number-words)')
        ->name('zanix.old.owner');
});

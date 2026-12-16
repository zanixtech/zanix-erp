<?php

namespace App\Providers;

use App\Billing\PlanLimits;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserSession;
use App\Notices\NoticeDisplay;
use App\Notices\SessionNoticeDisplay;
use App\Security\SecurityEventSubscriber;
use App\Tenancy\TenantAccess;
use App\Updates\Releases;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PlanLimits::class);
        $this->app->singleton(NoticeDisplay::class, SessionNoticeDisplay::class);
    }

    public function boot(): void
    {
        Event::subscribe(SecurityEventSubscriber::class);

        // Releases side by side (spec §4.8): a job for a tenant on another release goes to that release's worker.
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(Releases::class)->passOn($event->job, $event->connectionName));

        // API: 120 requests a minute per token (per IP before authentication).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->currentAccessToken()?->id ?: $request->ip()));
        // A person turned off can't use the API either: their tokens (a phone keeps one for 90 days) stop working at once.
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid) => $isValid
            && (! $token->tokenable instanceof User || $token->tokenable->is_active));
        // Signing in from an app: the account lockout (5 wrong tries) protects each account; this slows one address trying many.
        RateLimiter::for('api-sign-in', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // A read-only customer (trial over, unpaid, cancelled) can't change anything through the app (spec §8.1–8.3).
        // Signing in and notifications still work; console jobs aren't stopped here.
        foreach (['saving', 'deleting'] as $event) {
            Event::listen("eloquent.{$event}: *", function (string $name, array $models) {
                $model = $models[0] ?? null;
                if ((app()->runningInConsole() && ! app()->runningUnitTests()) || ! tenancy()->initialized || ! $model instanceof Model || $model->getConnectionName() === config('tenancy.database.central_connection')
                    || $model instanceof User || $model instanceof UserSession || $model instanceof UserDevice || $model instanceof SecurityEvent
                    || $model instanceof DatabaseNotification || $model instanceof PersonalAccessToken) { // signing in and security records still work
                    return;
                }
                app(TenantAccess::class)->assertWritable();
            });
        }
    }
}

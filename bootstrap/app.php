<?php

use App\Frontend\Area;
use App\Http\Middleware\NormalizeDigits;
use App\Http\Middleware\RedirectWww;
use App\Http\Middleware\StartSession;
use App\Support\ErrorReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Contracts\TenantCouldNotBeIdentifiedException;
use Stancl\Tenancy\Exceptions\NotASubdomainException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // www.<domain> → the apex, before the tenant panel treats "www" as a company.
        $middleware->prepend(RedirectWww::class);

        $middleware->append(NormalizeDigits::class);

        $middleware->web(replace: [BaseStartSession::class => StartSession::class]);

        // Joining words in amounts in words keep their spaces (" و "), so the
        // number-words screen gets its fields exactly as typed.
        $asTyped = fn (Request $request) => $request->is('next/'.config('zanix.owner_path').'/number-words', 'next/'.config('zanix.owner_path').'/number-words/*');
        $middleware->trimStrings(except: [$asTyped, NormalizeDigits::AS_TYPED]);
        $middleware->convertEmptyStringsToNull(except: [$asTyped]);

        // Marker group for routes served on both the main domain and tenant
        // subdomains (stancl/tenancy UniversalRoutes feature).
        $middleware->group('universal', []);

        // Signed-out people go to their own sign-in: customer portal, owner portal (main domain) or the ERP.
        $middleware->redirectGuestsTo(fn (Request $request) => match (Area::of($request)) {
            Area::Portal => '/next/portal/login',
            Area::Owner => '/next/'.config('zanix.owner_path').'/login',
            default => $request->getHost() === config('zanix.domain') ? '/next/'.config('zanix.owner_path').'/login' : '/next/login',
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every logged error carries the reference code the user was shown.
        $exceptions->context(fn () => ['reference' => ErrorReference::current()]);

        // A mistyped address is the visitor's mistake, not an application error.
        $exceptions->dontReport([
            TenantCouldNotBeIdentifiedException::class,
            NotASubdomainException::class,
        ]);

        // Unknown or mistyped company address: say so clearly (spec §4.10).
        $exceptions->render(function (TenantCouldNotBeIdentifiedException|NotASubdomainException $e, Request $request) {
            $message = __('There is no Zanix company at :host. Check the address for typing mistakes, or ask your administrator for the correct link.', [
                'host' => $request->getHost(),
            ]);

            return $request->expectsJson()
                ? response()->json(['message' => $message], 404)
                : response()->view('errors.tenant-not-found', ['message' => $message], 404);
        });

        // Unexpected errors: friendly message plus a reference code; the full
        // details are in the log under the same code (spec §4.10).
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug') || $e instanceof HttpExceptionInterface
                || $e instanceof ValidationException || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException || $e instanceof TokenMismatchException) {
                return null;
            }

            $reference = ErrorReference::current();
            $message = __('Zanix could not finish this request because of an unexpected error. Your data was not changed by the failed step. Try again; if it happens again, send this reference code to support: :reference', [
                'reference' => $reference,
            ]);

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'reference' => $reference], 500)
                : response()->view('errors.unexpected', ['message' => $message, 'reference' => $reference], 500);
        });
    })->create();

<?php

use App\Http\Middleware\EnforceSessionSecurity;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

// Main domain only. Tenant subdomains are served by the "app" Filament panel.
Route::domain(config('zanix.domain'))->group(function () {
    // Placeholder until the marketing website is built (spec §9.1).
    Route::view('/', 'home')->name('home');
});

// Tenant subdomains: small endpoints outside the panel.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->middleware(['web', InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, 'auth:web', EnforceSessionSecurity::class])
    ->group(function () {
        // Sent by the browser while the user is active (typing doesn't call the server),
        // so idle sign-out only happens when the person is really away (spec §4.9).
        Route::post('/zx/heartbeat', fn () => response()->noContent())->name('zanix.heartbeat');
    });

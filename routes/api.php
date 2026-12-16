<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentToolsController;
use App\Http\Middleware\BlockSuspendedTenant;
use App\Http\Middleware\SetApiLocale;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
| The open API (spec §3, §4.13): https://<company>.<domain>/api/v1/...
| Authenticated with personal API tokens (Authorization: Bearer <token>).
*/

// Signing in from an app (e.g. Zanix Field): email, password and the authenticator code give a 90-day token.
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->prefix('v1')
    ->middleware([InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, SetApiLocale::class, 'throttle:api-sign-in'])
    ->group(function () {
        Route::post('auth/token', [AccountController::class, 'signIn']);
    });

Route::domain('{subdomain}.'.config('zanix.domain'))
    ->prefix('v1')
    ->middleware([InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, 'auth:sanctum', SetApiLocale::class, 'throttle:api'])
    ->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
    ->group(function () {
        Route::delete('auth/token', [AccountController::class, 'signOut']);
        Route::get('me', [AccountController::class, 'me']);
        Route::get('reports', [DocumentToolsController::class, 'reports']);
        Route::get('reports/{key}', [DocumentToolsController::class, 'report'])->where('key', '[a-z0-9-]+');

        Route::get('doctypes', [DocumentController::class, 'docTypes']);
        Route::get('doctypes/{doctype}', [DocumentController::class, 'docType']);

        Route::post('{doctype}/calculate', [DocumentToolsController::class, 'calculate']);
        Route::get('{doctype}/{id}/actions', [DocumentToolsController::class, 'actions']);
        Route::post('{doctype}/{id}/actions/{name}', [DocumentToolsController::class, 'runAction'])->where('name', '[A-Za-z0-9_-]+');

        Route::get('{doctype}', [DocumentController::class, 'index']);
        Route::post('{doctype}', [DocumentController::class, 'store']);
        Route::get('{doctype}/{id}', [DocumentController::class, 'show']);
        Route::patch('{doctype}/{id}', [DocumentController::class, 'update']);
        Route::delete('{doctype}/{id}', [DocumentController::class, 'destroy']);
        Route::post('{doctype}/{id}/submit', [DocumentController::class, 'submit']);
        Route::post('{doctype}/{id}/cancel', [DocumentController::class, 'cancel']);
        Route::post('{doctype}/{id}/amend', [DocumentController::class, 'amend']);
        Route::get('{doctype}/{id}/activity', [DocumentController::class, 'activity']);
        Route::get('{doctype}/{id}/attachments', [DocumentController::class, 'attachments']);
        Route::post('{doctype}/{id}/attachments', [DocumentController::class, 'attach']);
        Route::get('{doctype}/{id}/pdf', [DocumentController::class, 'pdf']);
    });

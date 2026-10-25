<?php

use App\Http\Controllers\Api\DocumentController;
use App\Http\Middleware\BlockSuspendedTenant;
use App\Http\Middleware\SetApiLocale;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
| The open API (spec §3, §4.13): https://<company>.<domain>/api/v1/...
| Authenticated with personal API tokens (Authorization: Bearer <token>).
*/
Route::domain('{subdomain}.'.config('zanix.domain'))
    ->prefix('v1')
    ->middleware([InitializeTenancyBySubdomain::class, PreventAccessFromCentralDomains::class, BlockSuspendedTenant::class, 'auth:sanctum', SetApiLocale::class, 'throttle:api'])
    ->where(['doctype' => '[a-z0-9_]+', 'id' => '[0-9]+'])
    ->group(function () {
        Route::get('doctypes', [DocumentController::class, 'docTypes']);
        Route::get('doctypes/{doctype}', [DocumentController::class, 'docType']);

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

<?php

use Illuminate\Support\Facades\Route;

// Main domain only. Tenant subdomains are served by the "app" Filament panel.
Route::domain(config('zanix.domain'))->group(function () {
    // Placeholder until the marketing website is built (spec §9.1).
    Route::view('/', 'home')->name('home');
});

<?php

use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::middleware('guest')->group(function () {
    Volt::route('register', 'pages.auth.register')
        ->name('register');

    // Same address-autocomplete endpoint the authenticated "manage.*" group
    // uses for properties, just reachable pre-login for the registration
    // form's own location field. Throttled tighter than the authenticated
    // route (10/min vs 30/min) since there's no account yet to rate-limit by.
    Route::get('register/geocoding/autocomplete', [\App\Http\Controllers\GeocodingController::class, 'autocomplete'])
        ->middleware('throttle:10,1')
        ->name('register.geocoding.autocomplete');

    Volt::route('login', 'pages.auth.login')
        ->name('login');

    Volt::route('forgot-password', 'pages.auth.forgot-password')
        ->name('password.request');

    Volt::route('reset-password/{token}', 'pages.auth.reset-password')
        ->name('password.reset');
});

Route::middleware('auth')->group(function () {
    Volt::route('verify-email', 'pages.auth.verify-email')
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Volt::route('confirm-password', 'pages.auth.confirm-password')
        ->name('password.confirm');
});

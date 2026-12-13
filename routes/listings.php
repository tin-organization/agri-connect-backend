<?php

use App\Http\Controllers\ListingContactController;
use App\Support\ListingTypes;
use Illuminate\Support\Facades\Route;

// Routes shared by both markets; {type} is `produce` or `equipment`.

// Phone reveal (BE-2.3): logged in, complete profile, 20 an hour per user (config marketplace.contact_reveal)
Route::middleware(['user.jwt', 'profile.complete', 'throttle:contact-reveal'])->group(function () {
    Route::get('/listings/{type}/{id}/contact', [ListingContactController::class, 'show'])
        ->whereIn('type', ListingTypes::names())
        ->whereNumber('id');
});

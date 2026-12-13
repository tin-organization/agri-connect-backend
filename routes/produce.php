<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProduceController;
use App\Http\Controllers\ProducePurchaseController;

// Public routes - no login needed; a valid token is used for `is_owner` (BE-2.1)
Route::middleware(['user.jwt.optional'])->group(function () {
    Route::get('/produces', [ProduceController::class, 'index']);
    Route::get('/produces/{produce}', [ProduceController::class, 'show']);
    Route::get('/produces/{produce}/similar', [ProduceController::class, 'similar']);
});
//Route::get('/produces', [ProduceController::class, 'index'])->middleware('produce_location');

// Protected routes - require JWT authentication
Route::middleware(['user.jwt'])->group(function () {

    // Store new produce - validated by StoreProduceRequest; needs a complete profile (BE-1.4)
    Route::post('/produces', [ProduceController::class, 'store'])->middleware('profile.complete');

    // Update / delete produce - the controller checks ownership (403 for non-owners)
    Route::put('/produces/{produce}', [ProduceController::class, 'update']);

    Route::delete('/produces/{produce}', [ProduceController::class, 'destroy']);

    // Get user's own produces
    Route::get('/my-produces', [ProduceController::class, 'myProduces']);
});

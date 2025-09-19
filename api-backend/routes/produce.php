<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProduceControllers\ProduceController;
use App\Http\Controllers\ProduceControllers\ProducePurchaseController;

// Public routes - no authentication required
Route::get('/produces', [ProduceController::class, 'index']);
Route::get('/produces/{produce}', [ProduceController::class, 'show']);
//Route::get('/produces', [ProduceController::class, 'index'])->middleware('produce_location');

// Protected routes - require JWT authentication
Route::middleware(['user.jwt'])->group(function () {

    // Store new produce - requires both JWT auth and validation middleware
    Route::post('/produces', [ProduceController::class, 'store'])
        ->middleware('produce_validation');

    // Update produce - requires ownership middleware
    Route::put('/produces/{produce}', [ProduceController::class, 'update'])
        ->middleware('produce_ownership');

    // Delete produce - requires ownership middleware
    Route::delete('/produces/{produce}', [ProduceController::class, 'destroy'])
        ->middleware('produce_ownership');

    // Get user's own produces
    Route::get('/my-produces', [ProduceController::class, 'myProduces']);
});

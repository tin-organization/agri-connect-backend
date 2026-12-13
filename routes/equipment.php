<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\EquipmentController;

// Public routes - no login needed; a valid token is used for `is_owner` (BE-2.1)
Route::middleware(['user.jwt.optional'])->group(function () {
    Route::get('/equipment', [EquipmentController::class, 'index']);
    Route::get('/equipment/{equipment}', [EquipmentController::class, 'show']);
    Route::get('/equipment/{equipment}/similar', [EquipmentController::class, 'similar']);
});

Route::middleware(['user.jwt'])->group(function () {

    // Store new equipment - validated by StoreEquipmentRequest; needs a complete profile (BE-1.4)
    Route::post('/equipment', [EquipmentController::class, 'store'])->middleware('profile.complete');

    // Update / delete equipment - the controller checks ownership
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);

    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);

    // Get the user's own equipment
    Route::get('/my-equipment', [EquipmentController::class, 'myEquipment']);
});
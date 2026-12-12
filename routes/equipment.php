<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\EquipmentController;

// Public routes - no authentication required
Route::get('/equipment', [EquipmentController::class, 'index']);
Route::get('/equipment/{equipment}', [EquipmentController::class, 'show']);

Route::middleware(['user.jwt'])->group(function () {

    // Store new equipment - validated by StoreEquipmentRequest
    Route::post('/equipment', [EquipmentController::class, 'store']);

    // Update / delete equipment - the controller checks ownership
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);

    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);

    // Get the user's own equipment
    Route::get('/my-equipment', [EquipmentController::class, 'myEquipment']);
});
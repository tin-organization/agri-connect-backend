<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\EquipmentController;

// Public routes - no authentication required
Route::get('/equipment', [EquipmentController::class, 'index']);
Route::get('/equipment/{equipment}', [EquipmentController::class, 'show']);

Route::middleware(['user.jwt'])->group(function () {

<<<<<<< HEAD
    // Store new equipment - validated by StoreEquipmentRequest
    Route::post('/equipment', [EquipmentController::class, 'store']);

    // Update / delete equipment - the controller checks ownership
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);

    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);

    // Get the user's own equipment
=======
    // Store new produce - requires both JWT auth and validation middleware
    Route::post('/equipment', [EquipmentController::class, 'store'])
        ->middleware('equipment_validation');

    // Update produce - requires ownership middleware
    Route::put('/equipment/{equipment}', [EquipmentController::class, 'update']);

    // Delete produce - requires ownership middleware
    Route::delete('/equipment/{equipment}', [EquipmentController::class, 'destroy']);

    // Get user's own produces
>>>>>>> dev
    Route::get('/my-equipment', [EquipmentController::class, 'myEquipment']);
});
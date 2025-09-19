<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ConsultationController;


// Public routes (if any)
//Route::get('/consultations/public', [ConsultationController::class, 'index']); // optional public view

// Protected routes — require JWT authentication
Route::middleware(['user.jwt'])->group(function () {

    // CRUD operations for consultations
    Route::get('/consultations', [ConsultationController::class, 'index']); // current user's consultations
    Route::post('/consultations', [ConsultationController::class, 'store']);
    Route::post('/consultations/generate', [ConsultationController::class, 'generate']);
    Route::get('/consultations/{consultation}', [ConsultationController::class, 'show']);
    Route::put('/consultations/{consultation}', [ConsultationController::class, 'update']);
    Route::delete('/consultations/{consultation}', [ConsultationController::class, 'destroy']);

});

<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ConsultationController;

// Public routes - no authentication required
Route::get('/consultations', [ConsultationController::class, 'index']);
Route::get('/consultations/{consultation}', [ConsultationController::class, 'show']);

// Protected routes - require JWT authentication
Route::middleware(['user.jwt'])->group(function () {

    // Store new consultation - requires validation middleware
    Route::post('/consultations', [ConsultationController::class, 'store'])
        ->middleware('consultation_validation');

    // Generate consultation via AI
    Route::post('/consultations/generate', [ConsultationController::class, 'generate']);

    // Update consultation - requires ownership middleware
    Route::put('/consultations/{consultation}', [ConsultationController::class, 'update'])
        ->middleware('consultation_ownership');

    // Delete consultation - requires ownership middleware
    Route::delete('/consultations/{consultation}', [ConsultationController::class, 'destroy'])
        ->middleware('consultation_ownership');

    // Get user's own consultations
    Route::get('/my-consultations', [ConsultationController::class, 'myConsultations']);
});

<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ConsultationController;

// All consultation routes require JWT authentication
Route::middleware(['user.jwt'])->group(function () {

    // ── List & generate ───────────────────────────────────────────────────────
    // GET  /consultations          → index   (list user's consultations, supports ?status= and ?per_page=)
    // POST /consultations/generate → generate (start a new AI consultation, supports multipart images)
    Route::get('/consultations', [ConsultationController::class, 'index']);
    Route::post('/consultations/generate', [ConsultationController::class, 'generate']);

    // ── Single consultation CRUD ──────────────────────────────────────────────
    // GET    /consultations/{id}       → show
    // PUT    /consultations/{id}       → update
    // DELETE /consultations/{id}       → destroy
    Route::get('/consultations/{consultation}', [ConsultationController::class, 'show']);
    Route::put('/consultations/{consultation}', [ConsultationController::class, 'update']);
    Route::delete('/consultations/{consultation}', [ConsultationController::class, 'destroy']);

    // ── Multi-turn AI chat ────────────────────────────────────────────────────
    // POST /consultations/{id}/chat  → chat (follow-up message on existing consultation)
    Route::post('/consultations/{consultation}/chat', [ConsultationController::class, 'chat']);
});
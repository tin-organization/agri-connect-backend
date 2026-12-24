<?php

use App\Http\Controllers\BlockController;
use Illuminate\Support\Facades\Route;

// Moderation: blocking and reports (Phase 5, backend plan §3.10).

Route::middleware('user.jwt')->group(function () {
    Route::get('/blocks', [BlockController::class, 'index']);

    Route::get('/users/{id}/block', [BlockController::class, 'show'])->whereNumber('id');
    Route::post('/users/{id}/block', [BlockController::class, 'store'])->whereNumber('id');
    Route::delete('/users/{id}/block', [BlockController::class, 'destroy'])->whereNumber('id');
});

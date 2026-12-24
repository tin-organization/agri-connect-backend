<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

// Moderation: blocking and reports (Phase 5, backend plan §3.10).

Route::middleware('user.jwt')->group(function () {
    Route::get('/blocks', [BlockController::class, 'index']);

    Route::get('/users/{id}/block', [BlockController::class, 'show'])->whereNumber('id');
    Route::post('/users/{id}/block', [BlockController::class, 'store'])->whereNumber('id');
    Route::delete('/users/{id}/block', [BlockController::class, 'destroy'])->whereNumber('id');

    // Report a message, listing or blog post (BE-5.4): rate limit in config/moderation.php.
    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:reports');
});

// Admin moderation APIs (BE-5.6): logged in and users.role = admin.
Route::middleware(['user.jwt', 'admin'])->prefix('admin')->group(function () {
    Route::get('/reports', [AdminReportController::class, 'index']);
    Route::get('/reports/{id}', [AdminReportController::class, 'show'])->whereNumber('id');
    Route::post('/reports/{id}/decision', [AdminReportController::class, 'decision'])->whereNumber('id');
    Route::post('/reports/{id}/recheck', [AdminReportController::class, 'recheck'])->whereNumber('id');
});

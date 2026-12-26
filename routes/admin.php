<?php

use App\Http\Controllers\AdminActionController;
use App\Http\Controllers\AdminContactRevealController;
use App\Http\Controllers\AdminContentController;
use App\Http\Controllers\AdminStatsController;
use App\Http\Controllers\AdminUserController;
use Illuminate\Support\Facades\Route;

// Admin panel core APIs (Phase 9, backend plan §3.15, decisions AD1–AD6).
// Logged in and users.role = admin. Report APIs stay in routes/moderation.php (Phase 5, unchanged).
Route::middleware(['user.jwt', 'admin'])->prefix('admin')->group(function () {
    // Dashboard stats: summary, 30-day series, queue health, recent reports/users (BE-9.2).
    Route::get('/stats', [AdminStatsController::class, 'show']);

    // Users: list/search/filter, detail and direct suspend/unsuspend (BE-9.3).
    Route::get('/users', [AdminUserController::class, 'index']);
    Route::get('/users/{id}', [AdminUserController::class, 'show'])->whereNumber('id');
    Route::post('/users/{id}/suspend', [AdminUserController::class, 'suspend'])->whereNumber('id');
    Route::post('/users/{id}/unsuspend', [AdminUserController::class, 'unsuspend'])->whereNumber('id');

    // Content: produce, equipment and blog lists + direct delete (BE-9.4).
    Route::get('/produces', [AdminContentController::class, 'produces']);
    Route::get('/equipment', [AdminContentController::class, 'equipment']);
    Route::get('/blog', [AdminContentController::class, 'blogs']);
    Route::delete('/produces/{id}', [AdminContentController::class, 'destroyProduce'])->whereNumber('id');
    Route::delete('/equipment/{id}', [AdminContentController::class, 'destroyEquipment'])->whereNumber('id');
    Route::delete('/blog/{id}', [AdminContentController::class, 'destroyBlog'])->whereNumber('id');

    // Contact reveals: reveal log list + period top viewers/sellers summary (BE-9.5).
    Route::get('/contact-reveals', [AdminContactRevealController::class, 'index']);
    Route::get('/contact-reveals/summary', [AdminContactRevealController::class, 'summary']);

    // Audit log: read-only list of direct admin actions (BE-9.6).
    Route::get('/actions', [AdminActionController::class, 'index']);
});

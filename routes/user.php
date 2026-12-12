<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserController;

Route::post('/register', [UserController::class, 'register']);
Route::post('/login', [UserController::class, 'login']);

// Password reset (BE-1.8)
Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:forgot-password');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:reset-password');

Route::middleware('user.jwt')->group(function () {
    // Own profile (BE-1.6)
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::put('/profile/update', [ProfileController::class, 'update']); // old path, kept for one release
    Route::get('/profile/completion', [ProfileController::class, 'completion']);
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar']);
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar']);
    Route::post('/logout', [UserController::class, 'logout']);

});


<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\UserController;

Route::post('/register', [UserController::class, 'register']);
Route::post('/login', [UserController::class, 'login']);

Route::middleware('user.jwt')->group(function () {
    Route::get('/profile', [userController::class, 'profile']);
    Route::put('/profile/update', [userController::class, 'updateProfile']);
    Route::post('/logout', [userController::class, 'logout']);
});


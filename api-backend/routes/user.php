<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ConsultationController;

Route::post('/register', [UserController::class, 'register']);
Route::post('/login', [UserController::class, 'login']);

Route::post('/consultation', [ConsultationController::class, 'generate']);
Route::get('/consultations', [ConsultationController::class, 'index']);


Route::middleware('user.jwt')->group(function () {
    Route::get('/profile', [UserController::class, 'profile']);
    Route::put('/profile/update', [UserController::class, 'updateProfile']);
    Route::post('/logout', [UserController::class, 'logout']);


});

<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CartController;

Route::middleware(['user.jwt'])->group(function () {

    Route::post('/cart/add', [CartController::class, 'addToCart']);

    Route::get('/cart', [CartController::class, 'getCart']);

    Route::put('/cart/{id}',[CartController::class,'updateCart']);

    Route::delete('/cart/{id}',[CartController::class,'removeItem']);

});
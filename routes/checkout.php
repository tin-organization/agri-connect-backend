<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OrderController;

Route::middleware(['user.jwt'])->group(function () {

    Route::post('/checkout', [OrderController::class, 'checkout']);

});
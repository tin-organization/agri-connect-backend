<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BlogController;

/*
|--------------------------------------------------------------------------
| Blog API Routes
|--------------------------------------------------------------------------
|
| All blog-related routes are defined here.
| Public routes for viewing blogs and protected routes for blog management.
|
*/

// Public blog routes (anyone can view)
Route::get('/blogs', [BlogController::class, 'index']);
Route::get('/blogs/{id}', [BlogController::class, 'show']);
Route::get('/blogs/category/{category}', [BlogController::class, 'getByCategory']);
Route::get('/categories', [BlogController::class, 'getCategories']);
Route::get('/recent-blogs/{limit?}', [BlogController::class, 'getRecent']);

// Protected blog routes (require JWT authentication)
Route::middleware('user.jwt')->group(function () {
    Route::post('/blogs', [BlogController::class, 'store']);
    Route::put('/blogs/{id}', [BlogController::class, 'update']);
    Route::delete('/blogs/{id}', [BlogController::class, 'destroy']);
});

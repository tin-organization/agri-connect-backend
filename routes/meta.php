<?php

use App\Http\Controllers\LocationController;
use App\Http\Controllers\MetaController;
use Illuminate\Support\Facades\Route;

// Public reference data (categories, units, limits)
Route::get('/meta/marketplace', [MetaController::class, 'marketplace']);

// Divisions → districts → upazilas for address fields (BE-1.5)
Route::get('/locations', [LocationController::class, 'index']);

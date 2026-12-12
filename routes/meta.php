<?php

use App\Http\Controllers\MetaController;
use Illuminate\Support\Facades\Route;

// Public reference data (categories, units, limits)
Route::get('/meta/marketplace', [MetaController::class, 'marketplace']);

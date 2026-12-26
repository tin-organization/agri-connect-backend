<?php


use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware(['auth:sanctum'])->get('/user', function (Request $request) {
    return $request->user();
});


require __DIR__.'/user.php';
require __DIR__.'/blog.php';
require __DIR__.'/consultation.php';
require __DIR__.'/produce.php';
require __DIR__.'/equipment.php';
require __DIR__.'/listings.php';
require __DIR__.'/meta.php';
require __DIR__.'/messaging.php';
require __DIR__.'/moderation.php';
require __DIR__.'/admin.php';






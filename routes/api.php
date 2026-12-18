<?php

use Illuminate\Http\Request;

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

Route::middleware(['auth:api', 'ApiUserActive'])->get('/user', function (Request $request) {
    return $request->user();
});

// Authenticate with a personal access token (Bearer) created under Settings → API tokens.
// The token acts as its user: same business, permissions and permitted locations.
Route::prefix('v1')
    ->middleware(['auth:api', 'ApiUserActive'])
    ->group(function () {
        Route::get('products', [\App\Http\Controllers\Api\V1\ProductController::class, 'index']);
        Route::get('products/{id}', [\App\Http\Controllers\Api\V1\ProductController::class, 'show']);

        Route::get('contacts', [\App\Http\Controllers\Api\V1\ContactController::class, 'index']);
        Route::post('contacts', [\App\Http\Controllers\Api\V1\ContactController::class, 'store']);
        Route::get('contacts/{id}', [\App\Http\Controllers\Api\V1\ContactController::class, 'show']);

        Route::get('sells', [\App\Http\Controllers\Api\V1\SellController::class, 'index']);
        Route::get('sells/{id}', [\App\Http\Controllers\Api\V1\SellController::class, 'show']);
    });

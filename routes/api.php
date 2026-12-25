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

// The mobile app (mobile app/masar_erp): sign in for a token, then the same
// endpoints below, run with the portal's business context (api.context).
Route::prefix('v1')->group(function () {
    Route::post('auth/login', [\App\Http\Controllers\Api\V1\AuthController::class, 'login'])->middleware('throttle:10,1');
});
// The mobile app and personal access tokens (Bearer, created under Settings → API tokens).
// A token acts as its user: same business, permissions and permitted locations.
// api.context gives each request the session the portal's own code reads
// (business, currency, settings, time zone, language).
Route::prefix('v1')
    ->middleware(['auth:api', 'ApiUserActive', 'api.context'])
    ->group(function () {
        $v1 = 'App\\Http\\Controllers\\Api\\V1\\';

        Route::post('auth/logout', [$v1.'AuthController', 'logout']);
        Route::get('me', [$v1.'AuthController', 'me']);
        Route::post('auth/web-link', [$v1.'AuthController', 'webLink'])->middleware('throttle:60,1');

        Route::get('dashboard', [$v1.'DashboardController', 'index']);

        Route::get('cash-register', [$v1.'PosController', 'register']);
        Route::post('cash-register/open', [$v1.'PosController', 'openRegister']);
        Route::post('cash-register/close', [$v1.'PosController', 'closeRegister']);
        Route::get('pos/settings', [$v1.'PosController', 'settings']);
        Route::get('pos/products', [$v1.'PosController', 'products']);
        Route::post('pos/sales', [$v1.'PosController', 'storeSale']);

        Route::get('products', [$v1.'ProductController', 'index']);
        Route::get('products/{id}', [$v1.'ProductController', 'show']);

        Route::get('contacts', [$v1.'ContactController', 'index']);
        Route::post('contacts', [$v1.'ContactController', 'store']);
        Route::get('contacts/{id}', [$v1.'ContactController', 'show']);

        Route::get('sells', [$v1.'SellController', 'index']);
        Route::get('sells/{id}', [$v1.'SellController', 'show']);
        Route::get('sells/{id}/invoice', [$v1.'SellController', 'invoice']);
        Route::post('sells/{id}/payments', [$v1.'SellController', 'addPayment']);
    });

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
        Route::get('prayer-times', [$v1.'DashboardController', 'prayerTimes']);

        Route::get('cash-register', [$v1.'PosController', 'register']);
        Route::post('cash-register/open', [$v1.'PosController', 'openRegister']);
        Route::post('cash-register/close', [$v1.'PosController', 'closeRegister']);
        Route::get('pos/settings', [$v1.'PosController', 'settings']);
        Route::get('pos/products', [$v1.'PosController', 'products']);
        Route::post('pos/sales', [$v1.'PosController', 'storeSale']);

        Route::get('lookups', [$v1.'LookupController', 'index']);

        Route::get('products', [$v1.'ProductController', 'index']);
        Route::post('products', [$v1.'ProductController', 'store']);
        Route::get('products/{id}', [$v1.'ProductController', 'show']);
        Route::put('products/{id}', [$v1.'ProductController', 'update']);

        Route::get('inventory/variations', [$v1.'InventoryController', 'variations']);
        Route::get('purchases', [$v1.'InventoryController', 'purchases']);
        Route::post('purchases', [$v1.'InventoryController', 'storePurchase']);
        Route::get('purchases/{id}', [$v1.'InventoryController', 'purchase']);
        Route::put('purchases/{id}', [$v1.'InventoryController', 'updatePurchase']);
        Route::delete('purchases/{id}', [$v1.'InventoryController', 'deletePurchase']);
        Route::post('purchases/{id}/return', [$v1.'InventoryController', 'returnPurchase']);
        Route::post('purchases/{id}/payments', [$v1.'InventoryController', 'payPurchase']);
        Route::get('stock-transfers', [$v1.'InventoryController', 'transfers']);
        Route::post('stock-transfers', [$v1.'InventoryController', 'storeTransfer']);
        Route::get('stock-adjustments', [$v1.'InventoryController', 'adjustments']);
        Route::post('stock-adjustments', [$v1.'InventoryController', 'storeAdjustment']);

        Route::get('reports/profit-loss', [$v1.'ReportController', 'profitLoss']);
        Route::get('reports/trending-products', [$v1.'ReportController', 'trendingProducts']);
        Route::get('reports/expenses', [$v1.'ReportController', 'expenses']);
        Route::get('reports/stock', [$v1.'ReportController', 'stock']);
        Route::get('reports', [$v1.'ReportController', 'index']);
        Route::get('reports/show/{key}', [$v1.'ReportController', 'show']);

        Route::get('accounts', [$v1.'AccountController', 'index']);
        Route::get('accounts/{id}', [$v1.'AccountController', 'show']);
        Route::post('accounts/transfer', [$v1.'AccountController', 'transfer']);
        Route::post('accounts/deposit', [$v1.'AccountController', 'deposit']);

        Route::get('expenses', [$v1.'ExpenseController', 'index']);
        Route::post('expenses', [$v1.'ExpenseController', 'store']);

        // the general screens: every module described in App\Api\Records
        Route::get('records/{module}', [$v1.'RecordController', 'index']);
        Route::post('records/{module}', [$v1.'RecordController', 'store']);
        Route::get('records/{module}/new', [$v1.'RecordController', 'create']);
        Route::get('records/{module}/{id}', [$v1.'RecordController', 'show'])->whereNumber('id');
        Route::put('records/{module}/{id}', [$v1.'RecordController', 'update'])->whereNumber('id');
        Route::delete('records/{module}/{id}', [$v1.'RecordController', 'destroy'])->whereNumber('id');
        Route::get('records/{module}/{id}/edit', [$v1.'RecordController', 'edit'])->whereNumber('id');
        Route::post('records/{module}/{id}/{action}', [$v1.'RecordController', 'action'])->whereNumber('id');

        Route::get('hr/me', [$v1.'HrController', 'me']);
        Route::post('hr/clock-in', [$v1.'HrController', 'clockIn']);
        Route::post('hr/clock-out', [$v1.'HrController', 'clockOut']);
        Route::get('hr/attendance', [$v1.'HrController', 'attendance']);
        Route::get('hr/leave-form', [$v1.'HrController', 'leaveForm']);
        Route::get('hr/leave-requests', [$v1.'HrController', 'leaveRequests']);
        Route::post('hr/leave-requests', [$v1.'HrController', 'storeLeave']);
        Route::post('hr/leave-requests/{id}/decide', [$v1.'HrController', 'decideLeave']);
        Route::post('hr/leave-requests/{id}/cancel', [$v1.'HrController', 'cancelLeave']);

        Route::get('approvals', [$v1.'ApprovalController', 'index']);
        Route::post('approvals/{id}/decide', [$v1.'ApprovalController', 'decide']);

        Route::get('crm/board', [$v1.'CrmController', 'board']);
        Route::get('crm/leads', [$v1.'CrmController', 'leads']);
        Route::post('crm/leads', [$v1.'CrmController', 'storeLead']);
        Route::get('crm/leads/{id}', [$v1.'CrmController', 'lead']);
        Route::put('crm/leads/{id}', [$v1.'CrmController', 'updateLead']);
        Route::post('crm/leads/{id}/stage', [$v1.'CrmController', 'moveLead']);
        Route::post('crm/leads/{id}/convert-to-customer', [$v1.'CrmController', 'convertToCustomer']);
        Route::post('crm/leads/{id}/convert-to-quotation', [$v1.'CrmController', 'convertToQuotation']);
        Route::get('crm/my-tasks', [$v1.'CrmController', 'myTasks']);
        Route::post('crm/activities', [$v1.'CrmController', 'storeActivity']);
        Route::post('crm/activities/{id}/complete', [$v1.'CrmController', 'completeActivity']);

        Route::get('projects', [$v1.'ProjectController', 'index']);
        Route::post('projects', [$v1.'ProjectController', 'store']);
        Route::get('projects/{id}', [$v1.'ProjectController', 'show']);
        Route::put('projects/{id}', [$v1.'ProjectController', 'update']);
        Route::post('projects/{id}/tasks', [$v1.'ProjectController', 'storeTask']);
        Route::post('project-tasks/{id}/status', [$v1.'ProjectController', 'moveTask']);
        Route::post('project-tasks/{id}/comments', [$v1.'ProjectController', 'commentTask']);
        Route::post('project-tasks/{id}/time', [$v1.'ProjectController', 'logTime']);
        Route::delete('project-tasks/{id}', [$v1.'ProjectController', 'destroyTask']);

        Route::get('contacts', [$v1.'ContactController', 'index']);
        Route::post('contacts', [$v1.'ContactController', 'store']);
        Route::get('contacts/{id}', [$v1.'ContactController', 'show']);
        Route::put('contacts/{id}', [$v1.'ContactController', 'update']);
        Route::get('contacts/{id}/ledger', [$v1.'ContactController', 'ledger']);
        Route::post('contacts/{id}/pay-due', [$v1.'ContactController', 'payDue']);

        Route::get('sells', [$v1.'SellController', 'index']);
        Route::get('sells/{id}', [$v1.'SellController', 'show']);
        Route::get('sells/{id}/invoice', [$v1.'SellController', 'invoice']);
        Route::post('sells/{id}/payments', [$v1.'SellController', 'addPayment']);
    });

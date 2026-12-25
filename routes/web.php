<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountReportsController;
use App\Http\Controllers\AccountTypeController;
use App\Http\Controllers\Accounting\BudgetController;
use App\Http\Controllers\Accounting\ChartOfAccountController;
use App\Http\Controllers\Accounting\ChartOfAccountMappingController;
use App\Http\Controllers\Accounting\GlReportController;
use App\Http\Controllers\Accounting\JournalEntryController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ApprovalWorkflowController;
// use App\Http\Controllers\Auth;
use App\Http\Controllers\BackUpController;
use App\Http\Controllers\BankReconciliationController;
use App\Http\Controllers\BarcodeController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\BusinessLocationController;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CombinedPurchaseReturnController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CurrencyExchangeRateController;
use App\Http\Controllers\Crm\ActivityController as CrmActivityController;
use App\Http\Controllers\Crm\LeadController;
use App\Http\Controllers\Crm\LeadSourceController;
use App\Http\Controllers\Crm\PipelineController;
use App\Http\Controllers\Crm\PipelineStageController;
use App\Http\Controllers\CustomerGroupController;
use App\Http\Controllers\DashboardConfiguratorController;
use App\Http\Controllers\DiscountController;
use App\Http\Controllers\DocumentAndNoteController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FixedAssets\FixedAssetCategoryController;
use App\Http\Controllers\FixedAssets\FixedAssetController;
use App\Http\Controllers\GroupTaxController;
use App\Http\Controllers\Hr\AttendanceController;
use App\Http\Controllers\Hr\DepartmentController as HrDepartmentController;
use App\Http\Controllers\Hr\DesignationController as HrDesignationController;
use App\Http\Controllers\Hr\EmployeeController;
use App\Http\Controllers\Hr\LeaveRequestController;
use App\Http\Controllers\Hr\LeaveTypeController;
use App\Http\Controllers\Hr\PayrollComponentController;
use App\Http\Controllers\Hr\PayrollRunController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ImportOpeningStockController;
use App\Http\Controllers\ImportProductsController;
use App\Http\Controllers\ImportSalesController;
use App\Http\Controllers\InvoiceLayoutController;
use App\Http\Controllers\InvoiceSchemeController;
use App\Http\Controllers\LabelsController;
use App\Http\Controllers\LedgerDiscountController;
use App\Http\Controllers\Manufacturing\ManufacturingController;
use App\Http\Controllers\Manufacturing\WorkOrderController;
use App\Http\Controllers\LocationSettingsController;
use App\Http\Controllers\ManageUserController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OpeningStockController;
use App\Http\Controllers\PrinterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectTaskController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseRequisitionController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\ReportBuilderController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Restaurant;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesCommissionAgentController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SellController;
use App\Http\Controllers\SellingPriceGroupController;
use App\Http\Controllers\SellPosController;
use App\Http\Controllers\SellReturnController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\VanSalesTripController;
use App\Http\Controllers\VanSalesVehicleController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Controllers\TaxRateController;
use App\Http\Controllers\TransactionPaymentController;
use App\Http\Controllers\TypesOfServiceController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VariationTemplateController;
use App\Http\Controllers\WarrantyController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::middleware(['setData'])->group(function () {
    Route::get('/', function () {
        return view('welcome');
    });

    // users join through business/register or are added by an admin, so no generic sign-up
    Auth::routes(['register' => false, 'confirm' => false, 'verify' => false]);

    // the mobile app's web view: a one-time link from /api/v1/auth/web-link
    Route::get('/mobile/sso/{token}', [\App\Http\Controllers\MobileSsoController::class, 'open'])->middleware('throttle:30,1');
    // the same two posts again with a request limit (a later route on the same
    // method and path takes the place of the first)
    Route::post('password/email', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'sendResetLinkEmail'])->middleware('throttle:6,1')->name('password.email');
    Route::post('password/reset', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'reset'])->middleware('throttle:10,1')->name('password.update');

    Route::get('/business/register', [BusinessController::class, 'getRegister'])->name('business.getRegister');
    Route::post('/business/register', [BusinessController::class, 'postRegister'])->middleware('throttle:10,60')->name('business.postRegister');
    // the form checks as one types: enough for that, not for listing every username
    Route::post('/business/register/check-username', [BusinessController::class, 'postCheckUsername'])->middleware('throttle:60,1')->name('business.postCheckUsername');
    Route::post('/business/register/check-email', [BusinessController::class, 'postCheckEmail'])->middleware('throttle:60,1')->name('business.postCheckEmail');

    Route::get('/invoice/{token}', [SellPosController::class, 'showInvoice'])
        ->name('show_invoice')
        ->middleware('throttle:60,1');
    Route::get('/quote/{token}', [SellPosController::class, 'showInvoice'])
        ->name('show_quote')
        ->middleware('throttle:60,1');

    Route::get('/pay/{token}', [SellPosController::class, 'invoicePayment'])
        ->name('invoice_payment')
        ->middleware('throttle:60,1');
    Route::post('/confirm-payment/{id}', [SellPosController::class, 'confirmPayment'])
        ->name('confirm_payment')
        ->middleware('throttle:20,1');
});

//Routes for authenticated users only
Route::middleware(['setData', 'auth', 'SetSessionData', 'language', 'timezone', 'AdminSidebarMenu', 'CheckUserLogin'])->group(function () {
    Route::get('pos/payment/{id}', [SellPosController::class, 'edit'])->name('edit-pos-payment')->middleware('transaction.location:id');
    Route::get('service-staff-availability', [SellPosController::class, 'showServiceStaffAvailibility']);
    Route::get('pause-resume-service-staff-timer/{user_id}', [SellPosController::class, 'pauseResumeServiceStaffTimer']);
    Route::get('mark-as-available/{user_id}', [SellPosController::class, 'markAsAvailable']);

    Route::resource('purchase-requisition', PurchaseRequisitionController::class)->except(['edit', 'update'])->middleware('transaction.location:purchase_requisition');
    Route::post('/get-requisition-products', [PurchaseRequisitionController::class, 'getRequisitionProducts'])->name('get-requisition-products');
    Route::get('get-purchase-requisitions/{location_id}', [PurchaseRequisitionController::class, 'getPurchaseRequisitions']);
    Route::get('get-purchase-requisition-lines/{purchase_requisition_id}', [PurchaseRequisitionController::class, 'getPurchaseRequisitionLines'])->middleware('transaction.location:purchase_requisition_id');

    Route::resource('approval-workflows', ApprovalWorkflowController::class)->except(['show']);

    Route::get('my-approvals', [ApprovalController::class, 'index'])->name('my-approvals');
    Route::post('my-approvals/{id}/decide', [ApprovalController::class, 'decide'])->name('my-approvals.decide');

    Route::group(['prefix' => 'hr'], function () {
        Route::resource('departments', HrDepartmentController::class)->except(['show']);
        Route::resource('designations', HrDesignationController::class)->except(['show']);
        Route::resource('employees', EmployeeController::class);
        Route::post('employees/{id}/terminate', [EmployeeController::class, 'terminate'])->name('hr.employees.terminate');
        Route::post('employees/{id}/salary-structure', [EmployeeController::class, 'storeSalaryStructure'])->name('hr.employees.salary-structure');

        Route::get('attendance', [AttendanceController::class, 'index'])->name('hr.attendance.index');
        Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn'])->name('hr.attendance.clock-in');
        Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut'])->name('hr.attendance.clock-out');
        Route::get('attendance/create', [AttendanceController::class, 'create'])->name('hr.attendance.create');
        Route::post('attendance', [AttendanceController::class, 'store'])->name('hr.attendance.store');
        Route::get('attendance/{id}/edit', [AttendanceController::class, 'edit'])->name('hr.attendance.edit');
        Route::put('attendance/{id}', [AttendanceController::class, 'update'])->name('hr.attendance.update');
        Route::get('attendance-import', [AttendanceController::class, 'importForm'])->name('hr.attendance.import-form');
        Route::post('attendance-import', [AttendanceController::class, 'import'])->name('hr.attendance.import');

        Route::get('attendance-shifts', [AttendanceController::class, 'shiftsIndex'])->name('hr.shifts.index');
        Route::get('attendance-shifts/create', [AttendanceController::class, 'createShift'])->name('hr.shifts.create');
        Route::post('attendance-shifts', [AttendanceController::class, 'storeShift'])->name('hr.shifts.store');
        Route::get('attendance-shifts/{id}/edit', [AttendanceController::class, 'editShift'])->name('hr.shifts.edit');
        Route::put('attendance-shifts/{id}', [AttendanceController::class, 'updateShift'])->name('hr.shifts.update');
        Route::delete('attendance-shifts/{id}', [AttendanceController::class, 'destroyShift'])->name('hr.shifts.destroy');

        Route::get('holidays', [AttendanceController::class, 'holidaysIndex'])->name('hr.holidays.index');
        Route::post('holidays', [AttendanceController::class, 'storeHoliday'])->name('hr.holidays.store');
        Route::delete('holidays/{id}', [AttendanceController::class, 'destroyHoliday'])->name('hr.holidays.destroy');

        Route::resource('leave-types', LeaveTypeController::class)->except(['show']);

        Route::resource('leave-requests', LeaveRequestController::class)->only(['index', 'create', 'store']);
        Route::post('leave-requests/{id}/decide', [LeaveRequestController::class, 'decide'])->name('hr.leave-requests.decide');
        Route::post('leave-requests/{id}/cancel', [LeaveRequestController::class, 'cancel'])->name('hr.leave-requests.cancel');

        Route::resource('payroll-components', PayrollComponentController::class)->except(['show']);

        Route::resource('payroll-runs', PayrollRunController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('payroll-runs/{id}/approve', [PayrollRunController::class, 'approve'])->name('hr.payroll-runs.approve');
        Route::post('payroll-runs/{id}/post-to-ledger', [PayrollRunController::class, 'postToLedger'])->name('hr.payroll-runs.post-to-ledger');
        Route::post('payroll-runs/{id}/cancel', [PayrollRunController::class, 'cancel'])->name('hr.payroll-runs.cancel');
        Route::get('payslips/{id}/pdf', [PayrollRunController::class, 'payslipPdf'])->name('hr.payslips.pdf');
    });

    Route::group(['prefix' => 'crm'], function () {
        Route::get('leads/board', [LeadController::class, 'board'])->name('crm.leads.board');
        Route::post('leads/move-stage', [LeadController::class, 'postMoveStage'])->name('crm.leads.move-stage');
        Route::post('leads/{id}/convert-to-customer', [LeadController::class, 'convertToCustomer'])->name('crm.leads.convert-to-customer');
        Route::post('leads/{id}/convert-to-quotation', [LeadController::class, 'convertToQuotation'])->name('crm.leads.convert-to-quotation');
        Route::resource('leads', LeadController::class);

        Route::resource('pipelines', PipelineController::class)->except(['show']);
        Route::post('pipelines/{pipeline_id}/stages', [PipelineStageController::class, 'store'])->name('crm.pipeline-stages.store');
        Route::put('pipeline-stages/{id}', [PipelineStageController::class, 'update'])->name('crm.pipeline-stages.update');
        Route::delete('pipeline-stages/{id}', [PipelineStageController::class, 'destroy'])->name('crm.pipeline-stages.destroy');

        Route::resource('lead-sources', LeadSourceController::class)->except(['show']);

        Route::post('activities', [CrmActivityController::class, 'store'])->name('crm.activities.store');
        Route::post('activities/{id}/complete', [CrmActivityController::class, 'complete'])->name('crm.activities.complete');
        Route::get('my-tasks', [CrmActivityController::class, 'myTasks'])->name('crm.my-tasks');
    });

    Route::group(['prefix' => 'accounting'], function () {
        Route::resource('chart-of-accounts', ChartOfAccountController::class)->except(['show']);
        Route::post('chart-of-accounts-import-default', [ChartOfAccountController::class, 'importDefaultChart'])->name('accounting.chart-of-accounts.import-default');

        Route::get('setup', [ChartOfAccountMappingController::class, 'index'])->name('accounting.setup');
        Route::post('setup', [ChartOfAccountMappingController::class, 'update'])->name('accounting.setup.update');

        Route::resource('journal-entries', JournalEntryController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('journal-entries/{id}/reverse', [JournalEntryController::class, 'reverse'])->name('accounting.journal-entries.reverse');

        Route::get('reports/trial-balance', [GlReportController::class, 'trialBalance'])->name('accounting.reports.trial-balance');
        Route::get('reports/balance-sheet', [GlReportController::class, 'balanceSheet'])->name('accounting.reports.balance-sheet');
        Route::get('reports/profit-and-loss', [GlReportController::class, 'profitAndLoss'])->name('accounting.reports.profit-and-loss');
        Route::get('reports/general-ledger', [GlReportController::class, 'generalLedger'])->name('accounting.reports.general-ledger');
    });

    Route::resource('budgets', BudgetController::class)->except(['destroy']);
    Route::delete('budgets/{id}', [BudgetController::class, 'destroy'])->name('budgets.destroy');

    Route::group(['prefix' => 'bank-reconciliation'], function () {
        Route::resource('imports', BankReconciliationController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('imports/{id}/auto-match', [BankReconciliationController::class, 'autoMatch'])->name('bank-reconciliation.imports.auto-match');
        Route::post('lines/{line_id}/manual-match', [BankReconciliationController::class, 'manualMatch'])->name('bank-reconciliation.lines.manual-match');
        Route::post('lines/{line_id}/ignore', [BankReconciliationController::class, 'ignoreLine'])->name('bank-reconciliation.lines.ignore');
    });

    Route::resource('currency-rates', CurrencyExchangeRateController::class)->only(['index', 'store', 'destroy']);

    Route::group(['prefix' => 'document-library'], function () {
        Route::get('/', [DocumentController::class, 'index'])->name('document-library.index');
        Route::post('folders', [DocumentController::class, 'storeFolder'])->name('document-library.folders.store');
        Route::delete('folders/{folder_id}', [DocumentController::class, 'destroyFolder'])->name('document-library.folders.destroy');
        Route::get('folders/{folder_id}/permissions', [DocumentController::class, 'editFolderPermissions'])->name('document-library.folders.permissions');
        Route::post('folders/{folder_id}/permissions', [DocumentController::class, 'updateFolderPermissions'])->name('document-library.folders.permissions.update');
        Route::post('documents', [DocumentController::class, 'store'])->name('document-library.documents.store');
        Route::get('documents/{id}', [DocumentController::class, 'show'])->name('document-library.documents.show');
        Route::post('documents/{id}/versions', [DocumentController::class, 'addVersion'])->name('document-library.documents.versions.store');
        Route::delete('documents/{id}', [DocumentController::class, 'destroy'])->name('document-library.documents.destroy');
        Route::get('versions/{version_id}/download', [DocumentController::class, 'download'])->name('document-library.versions.download');
    });

    Route::resource('api-tokens', ApiTokenController::class)->only(['index', 'store', 'destroy']);
    Route::post('webhooks/{id}/test', [WebhookController::class, 'test'])->name('webhooks.test');
    Route::post('webhooks/deliveries/{delivery_id}/resend', [WebhookController::class, 'resend'])->name('webhooks.deliveries.resend');
    Route::resource('webhooks', WebhookController::class);

    Route::post('report-builder/run', [ReportBuilderController::class, 'run'])->name('report-builder.run');
    Route::get('report-builder/{id}/export', [ReportBuilderController::class, 'export'])->name('report-builder.export');
    Route::resource('report-builder', ReportBuilderController::class);

    Route::group(['prefix' => 'manufacturing'], function () {
        Route::resource('boms', ManufacturingController::class)->except(['show']);

        Route::resource('work-orders', WorkOrderController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('work-orders/{id}/start', [WorkOrderController::class, 'start'])->name('manufacturing.work-orders.start');
        Route::post('work-orders/{id}/complete', [WorkOrderController::class, 'complete'])->name('manufacturing.work-orders.complete');
        Route::post('work-orders/{id}/cancel', [WorkOrderController::class, 'cancel'])->name('manufacturing.work-orders.cancel');
    });

    Route::resource('projects', ProjectController::class);
    Route::post('projects/{project_id}/tasks', [ProjectTaskController::class, 'store'])->name('projects.tasks.store');
    Route::post('project-tasks/{id}/move-status', [ProjectTaskController::class, 'moveStatus'])->name('project-tasks.move-status');
    Route::post('project-tasks/{id}/comments', [ProjectTaskController::class, 'addComment'])->name('project-tasks.comments');
    Route::post('project-tasks/{id}/log-time', [ProjectTaskController::class, 'logTime'])->name('project-tasks.log-time');
    Route::delete('project-tasks/{id}', [ProjectTaskController::class, 'destroy'])->name('project-tasks.destroy');

    Route::group(['prefix' => 'fixed-assets'], function () {
        Route::resource('categories', FixedAssetCategoryController::class)->except(['show']);
        Route::resource('assets', FixedAssetController::class)->except(['destroy']);
        Route::post('assets/{id}/dispose', [FixedAssetController::class, 'dispose'])->name('fixed-assets.assets.dispose');
    });

    Route::get('/sign-in-as-user/{id}', [ManageUserController::class, 'signInAsUser'])->name('sign-in-as-user');

    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::get('/prayer-times', [HomeController::class, 'prayerTimes'])->name('prayer-times');
    Route::get('/home/get-totals', [HomeController::class, 'getTotals']);
    Route::get('/home/product-stock-alert', [HomeController::class, 'getProductStockAlert']);
    Route::get('/home/purchase-payment-dues', [HomeController::class, 'getPurchasePaymentDues']);
    Route::get('/home/sales-payment-dues', [HomeController::class, 'getSalesPaymentDues']);
    Route::post('/attach-medias-to-model', [HomeController::class, 'attachMediasToGivenModel'])->name('attach.medias.to.model');
    Route::get('/calendar', [HomeController::class, 'getCalendar'])->name('calendar');

    Route::post('/test-email', [BusinessController::class, 'testEmailConfiguration']);
    Route::post('/test-sms', [BusinessController::class, 'testSmsConfiguration']);
    Route::get('/business/settings', [BusinessController::class, 'getBusinessSettings'])->name('business.getBusinessSettings');
    Route::post('/business/update', [BusinessController::class, 'postBusinessSettings'])->name('business.postBusinessSettings');
    Route::get('/user/profile', [UserController::class, 'getProfile'])->name('user.getProfile');
    Route::post('/user/update', [UserController::class, 'updateProfile'])->name('user.updateProfile');
    Route::post('/user/update-password', [UserController::class, 'updatePassword'])->name('user.updatePassword');

    Route::resource('brands', BrandController::class)->except(['show']);


    Route::resource('tax-rates', TaxRateController::class)->except(['show']);

    Route::resource('units', UnitController::class)->except(['show']);

    Route::resource('ledger-discount', LedgerDiscountController::class)->only('edit', 'destroy', 'store', 'update');

    Route::post('check-mobile', [ContactController::class, 'checkMobile']);
    Route::get('/get-contact-due/{contact_id}', [ContactController::class, 'getContactDue']);
    Route::get('/contacts/payments/{contact_id}', [ContactController::class, 'getContactPayments']);
    Route::get('/contacts/map', [ContactController::class, 'contactMap']);
    Route::get('/contacts/update-status/{id}', [ContactController::class, 'updateStatus']);
    Route::get('/contacts/stock-report/{supplier_id}', [ContactController::class, 'getSupplierStockReport']);
    Route::get('/contacts/ledger', [ContactController::class, 'getLedger']);
    Route::post('/contacts/send-ledger', [ContactController::class, 'sendLedger']);
    Route::get('/contacts/import', [ContactController::class, 'getImportContacts'])->name('contacts.import');
    Route::post('/contacts/import', [ContactController::class, 'postImportContacts']);
    Route::post('/contacts/check-contacts-id', [ContactController::class, 'checkContactId']);
    Route::get('/contacts/customers', [ContactController::class, 'getCustomers']);
    Route::resource('contacts', ContactController::class);

    Route::get('taxonomies-ajax-index-page', [TaxonomyController::class, 'getTaxonomyIndexPage']);
    Route::resource('taxonomies', TaxonomyController::class)->except(['show']);

    Route::resource('variation-templates', VariationTemplateController::class)->except(['show']);

    Route::get('/products/download-excel', [ProductController::class, 'downloadExcel']);

    Route::get('/products/stock-history/{id}', [ProductController::class, 'productStockHistory']);
    Route::get('/delete-media/{media_id}', [ProductController::class, 'deleteMedia']);
    Route::post('/products/mass-deactivate', [ProductController::class, 'massDeactivate']);
    Route::get('/products/activate/{id}', [ProductController::class, 'activate']);
    Route::get('/products/view-product-group-price/{id}', [ProductController::class, 'viewGroupPrice']);
    Route::get('/products/add-selling-prices/{id}', [ProductController::class, 'addSellingPrices']);
    Route::post('/products/save-selling-prices', [ProductController::class, 'saveSellingPrices']);
    Route::post('/products/mass-delete', [ProductController::class, 'massDestroy']);
    Route::get('/products/view/{id}', [ProductController::class, 'view']);
    Route::get('/products/list', [ProductController::class, 'getProducts']);
    Route::get('/products/list-no-variation', [ProductController::class, 'getProductsWithoutVariations']);
    Route::post('/products/bulk-edit', [ProductController::class, 'bulkEdit']);
    Route::post('/products/bulk-update', [ProductController::class, 'bulkUpdate']);
    Route::post('/products/bulk-update-location', [ProductController::class, 'updateProductLocation']);
    Route::get('/products/get-product-to-edit/{product_id}', [ProductController::class, 'getProductToEdit']);

    Route::post('/products/get_sub_categories', [ProductController::class, 'getSubCategories']);
    Route::get('/products/get_sub_units', [ProductController::class, 'getSubUnits']);
    Route::post('/products/product_form_part', [ProductController::class, 'getProductVariationFormPart']);
    Route::post('/products/get_product_variation_row', [ProductController::class, 'getProductVariationRow']);
    Route::post('/products/get_variation_template', [ProductController::class, 'getVariationTemplate']);
    Route::get('/products/get_variation_value_row', [ProductController::class, 'getVariationValueRow']);
    Route::post('/products/check_product_sku', [ProductController::class, 'checkProductSku']);
    Route::post('/products/validate_variation_skus', [ProductController::class, 'validateVaritionSkus']); //validates multiple skus at once
    Route::get('/products/quick_add', [ProductController::class, 'quickAdd']);
    Route::post('/products/save_quick_product', [ProductController::class, 'saveQuickProduct']);
    Route::get('/products/get-combo-product-entry-row', [ProductController::class, 'getComboProductEntryRow']);

    Route::resource('products', ProductController::class);
    Route::get('/sells/copy-quotation/{id}', [SellPosController::class, 'copyQuotation'])->middleware('transaction.location:id');

    Route::post('/import-purchase-products', [PurchaseController::class, 'importPurchaseProducts']);
    Route::post('/purchases/update-status', [PurchaseController::class, 'updateStatus']);
    Route::get('/purchases/get_products', [PurchaseController::class, 'getProducts']);
    Route::get('/purchases/get_suppliers', [PurchaseController::class, 'getSuppliers']);
    Route::post('/purchases/get_purchase_entry_row', [PurchaseController::class, 'getPurchaseEntryRow']);
    Route::post('/purchases/check_ref_number', [PurchaseController::class, 'checkRefNumber']);
    Route::resource('purchases', PurchaseController::class)->except(['show'])->middleware('transaction.location:purchase');

    Route::get('/toggle-subscription/{id}', [SellPosController::class, 'toggleRecurringInvoices'])->middleware('transaction.location:id');
    Route::post('/sells/pos/get-types-of-service-details', [SellPosController::class, 'getTypesOfServiceDetails']);
    Route::get('/sells/subscriptions', [SellPosController::class, 'listSubscriptions']);
    Route::get('/sells/duplicate/{id}', [SellController::class, 'duplicateSell'])->middleware('transaction.location:id');
    Route::get('/sells/drafts', [SellController::class, 'getDrafts']);
    Route::get('/sells/convert-to-draft/{id}', [SellPosController::class, 'convertToInvoice'])->middleware('transaction.location:id');
    Route::get('/sells/convert-to-proforma/{id}', [SellPosController::class, 'convertToProforma'])->middleware('transaction.location:id');
    Route::get('/sells/quotations', [SellController::class, 'getQuotations']);
    Route::get('/sells/draft-dt', [SellController::class, 'getDraftDatables']);
    Route::resource('sells', SellController::class)->except(['store', 'show', 'update', 'destroy'])->middleware('transaction.location:sell');

    Route::get('/import-sales', [ImportSalesController::class, 'index']);
    Route::post('/import-sales/preview', [ImportSalesController::class, 'preview']);
    Route::post('/import-sales', [ImportSalesController::class, 'import']);
    Route::post('/revert-sale-import/{batch}', [ImportSalesController::class, 'revertSaleImport']);

    Route::get('/sells/pos/get_product_row/{variation_id}/{location_id}', [SellPosController::class, 'getProductRow']);
    Route::post('/sells/pos/get_payment_row', [SellPosController::class, 'getPaymentRow']);
    Route::post('/sells/pos/get-reward-details', [SellPosController::class, 'getRewardDetails']);
    Route::get('/sells/pos/get-recent-transactions', [SellPosController::class, 'getRecentTransactions']);
    Route::get('/sells/pos/get-product-suggestion', [SellPosController::class, 'getProductSuggestion']);
    Route::get('/sells/pos/get-featured-products/{location_id}', [SellPosController::class, 'getFeaturedProducts']);
    Route::get('/reset-mapping', [SellController::class, 'resetMapping']);

    Route::resource('pos', SellPosController::class)->except(['show'])->middleware('transaction.location:po');

    Route::resource('roles', RoleController::class)->except(['show']);

    Route::resource('users', ManageUserController::class);

    Route::resource('group-taxes', GroupTaxController::class)->except(['show']);

    Route::get('/barcodes/set_default/{id}', [BarcodeController::class, 'setDefault']);
    Route::resource('barcodes', BarcodeController::class)->except(['show']);

    //Invoice schemes..
    Route::get('/invoice-schemes/set_default/{id}', [InvoiceSchemeController::class, 'setDefault']);
    Route::resource('invoice-schemes', InvoiceSchemeController::class);

    //Print Labels
    Route::get('/labels/show', [LabelsController::class, 'show']);
    Route::get('/labels/add-product-row', [LabelsController::class, 'addProductRow']);
    Route::get('/labels/preview', [LabelsController::class, 'preview']);

    //Reports...
    Route::get('/reports/gst-purchase-report', [ReportController::class, 'gstPurchaseReport']);
    Route::get('/reports/gst-sales-report', [ReportController::class, 'gstSalesReport']);
    Route::get('/reports/get-stock-by-sell-price', [ReportController::class, 'getStockBySellingPrice']);
    Route::get('/reports/service-staff-report', [ReportController::class, 'getServiceStaffReport']);
    Route::get('/reports/service-staff-line-orders', [ReportController::class, 'serviceStaffLineOrders']);
    Route::get('/reports/table-report', [ReportController::class, 'getTableReport']);
    Route::get('/reports/profit-loss', [ReportController::class, 'getProfitLoss']);
    Route::get('/reports/purchase-sell', [ReportController::class, 'getPurchaseSell']);
    Route::get('/reports/customer-supplier', [ReportController::class, 'getCustomerSuppliers']);
    Route::get('/reports/stock-report', [ReportController::class, 'getStockReport']);
    Route::get('/reports/stock-details', [ReportController::class, 'getStockDetails']);
    Route::get('/reports/tax-report', [ReportController::class, 'getTaxReport']);
    Route::get('/reports/tax-details', [ReportController::class, 'getTaxDetails']);
    Route::get('/reports/trending-products', [ReportController::class, 'getTrendingProducts']);
    Route::get('/reports/expense-report', [ReportController::class, 'getExpenseReport']);
    Route::get('/reports/stock-adjustment-report', [ReportController::class, 'getStockAdjustmentReport']);
    Route::get('/reports/register-report', [ReportController::class, 'getRegisterReport']);
    Route::get('/reports/sales-representative-report', [ReportController::class, 'getSalesRepresentativeReport']);
    Route::get('/reports/sales-representative-total-expense', [ReportController::class, 'getSalesRepresentativeTotalExpense']);
    Route::get('/reports/sales-representative-total-sell', [ReportController::class, 'getSalesRepresentativeTotalSell']);
    Route::get('/reports/sales-representative-total-commission', [ReportController::class, 'getSalesRepresentativeTotalCommission']);
    Route::get('/reports/stock-expiry', [ReportController::class, 'getStockExpiryReport']);
    Route::get('/reports/stock-expiry-edit-modal/{purchase_line_id}', [ReportController::class, 'getStockExpiryReportEditModal']);
    Route::post('/reports/stock-expiry-update', [ReportController::class, 'updateStockExpiryReport'])->name('updateStockExpiryReport');
    Route::get('/reports/customer-group', [ReportController::class, 'getCustomerGroup']);
    Route::get('/reports/product-purchase-report', [ReportController::class, 'getproductPurchaseReport']);
    Route::get('/reports/product-sell-grouped-by', [ReportController::class, 'productSellReportBy']);
    Route::get('/reports/product-sell-report', [ReportController::class, 'getproductSellReport']);
    Route::get('/reports/product-sell-report-with-purchase', [ReportController::class, 'getproductSellReportWithPurchase']);
    Route::get('/reports/product-sell-grouped-report', [ReportController::class, 'getproductSellGroupedReport']);
    Route::get('/reports/lot-report', [ReportController::class, 'getLotReport']);
    Route::get('/reports/purchase-payment-report', [ReportController::class, 'purchasePaymentReport']);
    Route::get('/reports/sell-payment-report', [ReportController::class, 'sellPaymentReport']);
    Route::get('/reports/product-stock-details', [ReportController::class, 'productStockDetails']);
    Route::get('/reports/adjust-product-stock', [ReportController::class, 'adjustProductStock']);
    Route::get('/reports/get-profit/{by?}', [ReportController::class, 'getProfit']);
    Route::get('/reports/items-report', [ReportController::class, 'itemsReport']);
    Route::get('/reports/get-stock-value', [ReportController::class, 'getStockValue']);

    Route::get('business-location/activate-deactivate/{location_id}', [BusinessLocationController::class, 'activateDeactivateLocation']);

    //Business Location Settings...
    Route::prefix('business-location/{location_id}')->name('location.')->group(function () {
        Route::get('settings', [LocationSettingsController::class, 'index'])->name('settings');
        Route::post('settings', [LocationSettingsController::class, 'updateSettings'])->name('settings_update');
    });

    //Business Locations...
    Route::post('business-location/check-location-id', [BusinessLocationController::class, 'checkLocationId']);
    Route::resource('business-location', BusinessLocationController::class)->except(['show', 'destroy']);

    //Invoice layouts..
    Route::resource('invoice-layouts', InvoiceLayoutController::class)->except(['index', 'show', 'destroy']);

    Route::post('get-expense-sub-categories', [ExpenseCategoryController::class, 'getSubCategories']);

    //Expense Categories...
    Route::resource('expense-categories', ExpenseCategoryController::class)->except(['show']);

    //Expenses...
    Route::resource('expenses', ExpenseController::class)->except(['show'])->middleware('transaction.location:expense');

    //Transaction payments...
    Route::get('/payments/show-child-payments/{payment_id}', [TransactionPaymentController::class, 'showChildPayments'])->middleware('transaction.location:payment_id:payment');
    Route::get('/payments/view-payment/{payment_id}', [TransactionPaymentController::class, 'viewPayment'])->middleware('transaction.location:payment_id:payment');
    Route::get('/payments/add_payment/{transaction_id}', [TransactionPaymentController::class, 'addPayment'])->middleware('transaction.location:transaction_id');
    Route::get('/payments/pay-contact-due/{contact_id}', [TransactionPaymentController::class, 'getPayContactDue']);
    Route::post('/payments/pay-contact-due', [TransactionPaymentController::class, 'postPayContactDue']);
    Route::resource('payments', TransactionPaymentController::class)->except(['index', 'create'])->middleware('transaction.location:payment:payment');

    //Printers...
    Route::resource('printers', PrinterController::class)->except(['show']);

    Route::get('/stock-adjustments/remove-expired-stock/{purchase_line_id}', [StockAdjustmentController::class, 'removeExpiredStock']);
    Route::post('/stock-adjustments/get_product_row', [StockAdjustmentController::class, 'getProductRow']);
    Route::resource('stock-adjustments', StockAdjustmentController::class)->except(['edit', 'update'])->middleware('transaction.location:stock_adjustment');

    Route::get('/cash-register/register-details', [CashRegisterController::class, 'getRegisterDetails']);
    Route::get('/cash-register/close-register/{id?}', [CashRegisterController::class, 'getCloseRegister']);
    Route::post('/cash-register/close-register', [CashRegisterController::class, 'postCloseRegister']);
    Route::resource('cash-register', CashRegisterController::class)->except(['edit', 'update', 'destroy']);

    //Import products
    Route::get('/import-products', [ImportProductsController::class, 'index']);
    Route::post('/import-products/store', [ImportProductsController::class, 'store']);

    //Sales Commission Agent
    Route::resource('sales-commission-agents', SalesCommissionAgentController::class)->except(['show']);

    //Stock Transfer
    Route::get('stock-transfers/print/{id}', [StockTransferController::class, 'printInvoice'])->middleware('transaction.location:id:transfer');
    Route::post('stock-transfers/update-status/{id}', [StockTransferController::class, 'updateStatus'])->middleware('transaction.location:id:transfer');
    Route::resource('stock-transfers', StockTransferController::class)->middleware('transaction.location:stock_transfer:transfer');

    //Van Sales
    Route::resource('van-sales-vehicles', VanSalesVehicleController::class)->only(['index', 'create', 'store', 'edit', 'update']);
    Route::post('van-sales-trips/{id}/submit-for-approval', [VanSalesTripController::class, 'submitForApproval']);
    Route::post('van-sales-trips/{id}/approve', [VanSalesTripController::class, 'approve']);
    Route::post('van-sales-trips/{id}/reject', [VanSalesTripController::class, 'reject']);
    Route::resource('van-sales-trips', VanSalesTripController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('/opening-stock/add/{product_id}', [OpeningStockController::class, 'add']);
    Route::post('/opening-stock/save', [OpeningStockController::class, 'save']);

    //Customer Groups
    Route::resource('customer-group', CustomerGroupController::class)->except(['show']);

    //Import opening stock
    Route::get('/import-opening-stock', [ImportOpeningStockController::class, 'index']);
    Route::post('/import-opening-stock/store', [ImportOpeningStockController::class, 'store']);

    //Sell return
    Route::get('validate-invoice-to-return/{invoice_no}', [SellReturnController::class, 'validateInvoiceToReturn']);
    Route::resource('sell-return', SellReturnController::class)->except(['create', 'edit', 'update'])->middleware('transaction.location:sell_return');
    Route::get('/sell-return/print/{id}', [SellReturnController::class, 'printInvoice'])->middleware('transaction.location:id');
    Route::get('/sell-return/add/{id}', [SellReturnController::class, 'add'])->middleware('transaction.location:id');

    //Backup
    Route::get('backup/download/{file_name}', [BackUpController::class, 'download']);
    Route::post('backup/delete/{file_name}', [BackUpController::class, 'delete']);
    Route::resource('backup', BackUpController::class)->only('index', 'create');

    Route::get('selling-price-group/activate-deactivate/{id}', [SellingPriceGroupController::class, 'activateDeactivate']);
    Route::get('update-product-price', [SellingPriceGroupController::class, 'updateProductPrice'])->name('update-product-price');
    Route::get('export-product-price', [SellingPriceGroupController::class, 'export']);
    Route::post('import-product-price', [SellingPriceGroupController::class, 'import']);

    Route::resource('selling-price-group', SellingPriceGroupController::class)->except(['show']);

    Route::get('notification/get-template/{transaction_id}/{template_for}', [NotificationController::class, 'getTemplate']);
    Route::post('notification/send', [NotificationController::class, 'send']);

    Route::post('/purchase-return/update', [CombinedPurchaseReturnController::class, 'update']);
    Route::get('/purchase-return/edit/{id}', [CombinedPurchaseReturnController::class, 'edit'])->middleware('transaction.location:id');
    Route::post('/purchase-return/save', [CombinedPurchaseReturnController::class, 'save']);
    Route::post('/purchase-return/get_product_row', [CombinedPurchaseReturnController::class, 'getProductRow']);
    Route::get('/purchase-return/create', [CombinedPurchaseReturnController::class, 'create']);
    Route::get('/purchase-return/add/{id}', [PurchaseReturnController::class, 'add'])->middleware('transaction.location:id');
    Route::resource('/purchase-return', PurchaseReturnController::class)->except(['create', 'edit', 'update'])->middleware('transaction.location:purchase_return');

    Route::get('/discount/activate/{id}', [DiscountController::class, 'activate']);
    Route::post('/discount/mass-deactivate', [DiscountController::class, 'massDeactivate']);
    Route::resource('discount', DiscountController::class)->except(['show']);

    Route::prefix('account')->group(function () {
        Route::resource('/account', AccountController::class)->except(['destroy']);
        Route::get('/fund-transfer/{id}', [AccountController::class, 'getFundTransfer']);
        Route::post('/fund-transfer', [AccountController::class, 'postFundTransfer']);
        Route::get('/deposit/{id}', [AccountController::class, 'getDeposit']);
        Route::post('/deposit', [AccountController::class, 'postDeposit']);
        Route::get('/close/{id}', [AccountController::class, 'close']);
        Route::get('/activate/{id}', [AccountController::class, 'activate']);
        Route::get('/delete-account-transaction/{id}', [AccountController::class, 'destroyAccountTransaction']);
        Route::get('/edit-account-transaction/{id}', [AccountController::class, 'editAccountTransaction']);
        Route::post('/update-account-transaction/{id}', [AccountController::class, 'updateAccountTransaction']);
        Route::get('/get-account-balance/{id}', [AccountController::class, 'getAccountBalance']);
        Route::get('/balance-sheet', [AccountReportsController::class, 'balanceSheet']);
        Route::get('/trial-balance', [AccountReportsController::class, 'trialBalance']);
        Route::get('/payment-account-report', [AccountReportsController::class, 'paymentAccountReport']);
        Route::get('/link-account/{id}', [AccountReportsController::class, 'getLinkAccount']);
        Route::post('/link-account', [AccountReportsController::class, 'postLinkAccount']);
        Route::get('/cash-flow', [AccountController::class, 'cashFlow']);
    });

    Route::resource('account-types', AccountTypeController::class)->except(['index', 'show']);

    //Restaurant module
    Route::prefix('modules')->group(function () {
        Route::resource('tables', Restaurant\TableController::class);
        Route::resource('modifiers', Restaurant\ModifierSetsController::class)->except(['show']);

        //Map modifier to products
        Route::get('/product-modifiers/{id}/edit', [Restaurant\ProductModifierSetController::class, 'edit']);
        Route::post('/product-modifiers/{id}/update', [Restaurant\ProductModifierSetController::class, 'update']);
        Route::get('/product-modifiers/product-row/{product_id}', [Restaurant\ProductModifierSetController::class, 'product_row']);

        Route::get('/add-selected-modifiers', [Restaurant\ProductModifierSetController::class, 'add_selected_modifiers']);

        Route::get('/kitchen', [Restaurant\KitchenController::class, 'index']);
        Route::post('/kitchen/mark-as-cooked/{id}', [Restaurant\KitchenController::class, 'markAsCooked']);
        Route::post('/refresh-orders-list', [Restaurant\KitchenController::class, 'refreshOrdersList']);
        Route::post('/refresh-line-orders-list', [Restaurant\KitchenController::class, 'refreshLineOrdersList']);

        Route::get('/orders', [Restaurant\OrderController::class, 'index']);
        Route::post('/orders/mark-as-served/{id}', [Restaurant\OrderController::class, 'markAsServed']);
        Route::get('/data/get-pos-details', [Restaurant\DataController::class, 'getPosDetails']);
        Route::post('/orders/mark-line-order-as-served/{id}', [Restaurant\OrderController::class, 'markLineOrderAsServed']);
        Route::get('/print-line-order', [Restaurant\OrderController::class, 'printLineOrder']);
    });

    Route::get('bookings/get-todays-bookings', [Restaurant\BookingController::class, 'getTodaysBookings']);
    Route::resource('bookings', Restaurant\BookingController::class)->except(['create', 'edit']);

    Route::resource('types-of-service', TypesOfServiceController::class)->except(['show']);
    Route::get('sells/edit-shipping/{id}', [SellController::class, 'editShipping'])->middleware('transaction.location:id');
    Route::put('sells/update-shipping/{id}', [SellController::class, 'updateShipping'])->middleware('transaction.location:id');
    Route::get('shipments', [SellController::class, 'shipments']);

    Route::resource('warranties', WarrantyController::class)->except(['show', 'destroy']);

    Route::resource('dashboard-configurator', DashboardConfiguratorController::class)
    ->only(['edit', 'update']);

    Route::get('view-media/{model_id}', [SellController::class, 'viewMedia'])->middleware('transaction.location:model_id');

    //common controller for document & note
    Route::get('get-document-note-page', [DocumentAndNoteController::class, 'getDocAndNoteIndexPage']);
    Route::post('post-document-upload', [DocumentAndNoteController::class, 'postMedia']);
    Route::resource('note-documents', DocumentAndNoteController::class);
    Route::resource('purchase-order', PurchaseOrderController::class)->middleware('transaction.location:purchase_order');
    Route::get('get-purchase-orders/{contact_id}', [PurchaseOrderController::class, 'getPurchaseOrders']);
    Route::get('get-purchase-order-lines/{purchase_order_id}', [PurchaseController::class, 'getPurchaseOrderLines'])->middleware('transaction.location:purchase_order_id');
    Route::get('edit-purchase-orders/{id}/status', [PurchaseOrderController::class, 'getEditPurchaseOrderStatus'])->middleware('transaction.location:id');
    Route::put('update-purchase-orders/{id}/status', [PurchaseOrderController::class, 'postEditPurchaseOrderStatus'])->middleware('transaction.location:id');
    Route::resource('sales-order', SalesOrderController::class)->only(['index']);
    Route::get('get-sales-orders/{customer_id}', [SalesOrderController::class, 'getSalesOrders']);
    Route::get('get-sales-order-lines', [SellPosController::class, 'getSalesOrderLines']);
    Route::get('edit-sales-orders/{id}/status', [SalesOrderController::class, 'getEditSalesOrderStatus']);
    Route::put('update-sales-orders/{id}/status', [SalesOrderController::class, 'postEditSalesOrderStatus']);
    Route::get('reports/activity-log', [ReportController::class, 'activityLog']);
    Route::get('user-location/{latlng}', [HomeController::class, 'getUserLocation']);
});

//common route
Route::middleware(['auth'])->group(function () {
    Route::get('/logout', [App\Http\Controllers\Auth\LoginController::class, 'logout'])->name('logout');
});

Route::middleware(['setData', 'auth', 'SetSessionData', 'language', 'timezone'])->group(function () {
    Route::get('/load-more-notifications', [HomeController::class, 'loadMoreNotifications']);
    Route::get('/get-total-unread', [HomeController::class, 'getTotalUnreadNotifications']);
    Route::get('/purchases/print/{id}', [PurchaseController::class, 'printInvoice'])->middleware('transaction.location:id');
    Route::get('/purchases/{id}', [PurchaseController::class, 'show']);
    Route::get('/download-purchase-order/{id}/pdf', [PurchaseOrderController::class, 'downloadPdf'])->name('purchaseOrder.downloadPdf')->middleware('transaction.location:id');
    Route::get('/sells/{id}', [SellController::class, 'show'])->middleware('transaction.location:id');
    Route::get('/sells/{transaction_id}/print', [SellPosController::class, 'printInvoice'])->name('sell.printInvoice')->middleware('transaction.location:transaction_id');
    Route::get('/download-sells/{transaction_id}/pdf', [SellPosController::class, 'downloadPdf'])->name('sell.downloadPdf')->middleware('transaction.location:transaction_id');
    Route::get('/download-quotation/{id}/pdf', [SellPosController::class, 'downloadQuotationPdf'])
        ->name('quotation.downloadPdf')->middleware('transaction.location:id');
    Route::get('/download-packing-list/{id}/pdf', [SellPosController::class, 'downloadPackingListPdf'])
        ->name('packing.downloadPdf')->middleware('transaction.location:id');
    Route::get('/sells/invoice-url/{id}', [SellPosController::class, 'showInvoiceUrl'])->middleware('transaction.location:id');
    Route::get('/show-notification/{id}', [HomeController::class, 'showNotification']);
});
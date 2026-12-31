<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CompatibilityController;
use App\Http\Controllers\Api\DuePaymentController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoicePrintController;
use App\Http\Controllers\Api\LicenseController;
use App\Http\Controllers\Api\ManagerController;
use App\Http\Controllers\Api\OwnerDashboardController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductImportController;
use App\Http\Controllers\Api\SaleReturnController;
use App\Http\Controllers\Api\WarrantyController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\StoreDashboardController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SmsSettingController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\OwnerPurchaseController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\StockAdjustmentController;
use App\Http\Controllers\Api\StockHistoryController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\TillSwitchController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login']);
    // Public invoice link from SMS: domain/{invoice_number} (legacy token also works, no auth).
    Route::get('public-invoice/{token}', [InvoiceController::class, 'publicShow'])
        ->middleware('rate.limit:public_invoice');
    Route::post('auth/manager-login', [AuthController::class, 'managerLogin']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/credentials', [AuthController::class, 'credentials'])->middleware('owner.only');
        Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('owner.only');
        // Manager self-service password change; controller enforces Manager.
        // must.change.credentials is owner-only and never blocks managers.
        Route::post('auth/manager-credentials', [AuthController::class, 'managerCredentials']);
        Route::post('auth/manager-logout', [AuthController::class, 'managerLogout']);

        // License status for the frontend guard / blocked screens. Owner
        // and manager may both read it; EnsureLicenseActive exempts
        // these routes so they stay reachable while waiting for
        // activation, after a rejection, or while expired/disabled.
        // The waiting screen polls license-activation-status every 30
        // seconds (the POS polls the admin site server-side); the
        // owner-only re-request sends a fresh activation request
        // after a rejection.
        Route::get('license-status', [LicenseController::class, 'status']);
        Route::post('license-activation-status', [LicenseController::class, 'activationStatus'])
            ->middleware('throttle:30,1');
        Route::post('license-activation-re-request', [LicenseController::class, 'reRequestActivation'])
            ->middleware('throttle:5,1');

        Route::middleware('must.change.credentials')->get('me', [AuthController::class, 'me']);
        Route::get('owner/summary', [OwnerDashboardController::class, 'summary'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::post('stores', [StoreController::class, 'store'])
            ->middleware(['owner.only', 'must.change.credentials', 'rate.limit:store_create']);
        Route::put('stores/{storeId}', [StoreController::class, 'update'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('managers', [ManagerController::class, 'index'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('managers', [ManagerController::class, 'store'])
            ->middleware(['owner.only', 'must.change.credentials', 'rate.limit:manager_create']);
        Route::delete('managers/{manager}', [ManagerController::class, 'destroy'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('till/switch', [TillSwitchController::class, 'switch'])
            ->middleware(['owner.only', 'must.change.credentials', 'rate.limit:till_switch']);

        Route::get('categories', [CategoryController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('categories', [CategoryController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
            ->middleware('must.change.credentials');

        // Brands are owner-wide shared (like suppliers): owner (super
        // admin) and store managers list/add/edit the owner's brands
        // with no store_id needed (a legacy store_id is ignored); only
        // the owner may remove a brand, and not while products use it
        // (enforced in BrandPolicy/controller).
        Route::get('brands', [BrandController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('brands', [BrandController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::put('brands/{brand}', [BrandController::class, 'update'])
            ->middleware('must.change.credentials');
        Route::patch('brands/{brand}', [BrandController::class, 'update'])
            ->middleware('must.change.credentials');
        Route::delete('brands/{brand}', [BrandController::class, 'destroy'])
            ->middleware('must.change.credentials');

        Route::get('products', [ProductController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('products', [ProductController::class, 'store'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::delete('products/{product}', [ProductController::class, 'destroy'])
            ->middleware('must.change.credentials');
        Route::get('deleted-products', [ProductController::class, 'deletedIndex'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('products/{product}/restore', [ProductController::class, 'restore'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('products/resolve-barcode', [ProductController::class, 'resolveBarcode'])
            ->middleware(['must.change.credentials', 'rate.limit:barcode_lookup']);
        Route::post('products/import', [ProductImportController::class, 'import'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('products/export', [ProductImportController::class, 'export'])
            ->middleware(['must.change.credentials', 'rate.limit:export']);

        Route::get('customers', [ContactController::class, 'customers'])
            ->middleware('must.change.credentials');
        Route::post('customers', [ContactController::class, 'storeCustomer'])
            ->middleware(['owner.only', 'must.change.credentials']);
        // Suppliers are owner-wide shared: owner (super admin) and store
        // managers both list/add; only the owner may remove one.
        Route::get('suppliers', [ContactController::class, 'suppliers'])
            ->middleware('must.change.credentials');
        Route::post('suppliers', [ContactController::class, 'storeSupplier'])
            ->middleware('must.change.credentials');
        Route::delete('suppliers/{id}', [ContactController::class, 'destroySupplier'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('compatibilities', [CompatibilityController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('compatibilities', [CompatibilityController::class, 'store'])
            ->middleware(['owner.only', 'must.change.credentials']);

        // Purchases: a manager submits a purchase request for their own
        // store (forced in the controller) and lists that store's
        // pending/rejected/confirmed purchases; the owner lists/creates
        // for any of their stores. Only the owner approves/rejects below,
        // and stock is posted only on that approval.
        Route::get('purchases', [PurchaseController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('purchases', [PurchaseController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::post('purchases/{purchaseId}/submit', [PurchaseController::class, 'submit'])
            ->middleware('must.change.credentials');
        Route::post('purchases/{purchaseId}/approve', [PurchaseController::class, 'approve'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('purchases/{purchaseId}/reject', [PurchaseController::class, 'reject'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('purchases/{purchaseId}/receive', [PurchaseController::class, 'receive'])
            ->middleware('must.change.credentials');
        Route::post('purchases/{purchaseId}/finalize', [PurchaseController::class, 'finalize'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('owner-purchases', [OwnerPurchaseController::class, 'index'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('owner-purchases', [OwnerPurchaseController::class, 'store'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::delete('owner-purchases/{id}', [OwnerPurchaseController::class, 'destroy'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('owner-purchases/{id}/distribute', [OwnerPurchaseController::class, 'distribute'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('owner-distributions', [OwnerPurchaseController::class, 'distributions'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('supplier-report', [OwnerPurchaseController::class, 'supplierReport'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::post('stock-adjustments', [StockAdjustmentController::class, 'store'])
            ->middleware('must.change.credentials');
        Route::post('stock-adjustments/{stockAdjustment}/approve', [StockAdjustmentController::class, 'approve'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('stock-history', [StockHistoryController::class, 'index'])
            ->middleware('must.change.credentials');

        Route::get('invoices', [InvoiceController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('invoices', [InvoiceController::class, 'store'])
            ->middleware(['must.change.credentials', 'rate.limit:invoice_create']);
        Route::get('invoices/{invoiceId}', [InvoiceController::class, 'show'])
            ->middleware('must.change.credentials');
        Route::delete('invoices/{invoiceId}', [InvoiceController::class, 'destroy'])
            ->middleware('must.change.credentials');
        Route::get('return-products', [InvoiceController::class, 'returnProducts'])
            ->middleware('must.change.credentials');
        Route::get('sell-report', [InvoiceController::class, 'sellReport'])
            ->middleware('must.change.credentials'); 
        Route::get('invoices/{invoice}/print', [InvoicePrintController::class, 'show'])
            ->middleware('must.change.credentials');
        Route::post('invoices/{invoice}/void', [SaleReturnController::class, 'void'])
            ->middleware('must.change.credentials');
        Route::post('sale-returns/{saleReturn}/approve', [SaleReturnController::class, 'approve'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('warranties', [WarrantyController::class, 'warranties'])
            ->middleware('must.change.credentials');
        Route::post('warranty/claims', [WarrantyController::class, 'storeClaim'])
            ->middleware('must.change.credentials');
        Route::get('warranty/claims', [WarrantyController::class, 'index'])
            ->middleware('must.change.credentials');

        Route::get('expenses', [FinanceController::class, 'indexExpenses'])
            ->middleware('must.change.credentials');
        Route::post('expenses', [FinanceController::class, 'storeExpense'])
            ->middleware('must.change.credentials');
        Route::post('expenses/{expense}/approve', [FinanceController::class, 'approveExpense'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::post('expenses/{expense}/reject', [FinanceController::class, 'rejectExpense'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('payment-accounts', [FinanceController::class, 'indexPaymentAccounts'])
            ->middleware('must.change.credentials');
        // Payment options: owner (super admin) adds to any of their stores,
        // a manager adds only to their own store (forced in the controller);
        // only the owner may edit or remove one.
        Route::post('payment-accounts', [FinanceController::class, 'storePaymentAccount'])
            ->middleware('must.change.credentials');
        Route::put('payment-accounts/{id}', [FinanceController::class, 'updatePaymentAccount'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::delete('payment-accounts/{id}', [FinanceController::class, 'destroyPaymentAccount'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('cash-sessions', [FinanceController::class, 'indexCashSessions'])
            ->middleware('must.change.credentials');
        Route::post('cash-sessions', [FinanceController::class, 'openCashSession'])
            ->middleware('must.change.credentials');
        Route::post('cash-sessions/{session}/close', [FinanceController::class, 'closeCashSession'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('reports/profit', [ReportController::class, 'profit'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::get('reports/sales', [ReportController::class, 'sales'])
            ->middleware('must.change.credentials');
        Route::get('reports/export', [ReportController::class, 'export'])
            ->middleware(['owner.only', 'must.change.credentials', 'rate.limit:export']);

        Route::get('store/dashboard', [StoreDashboardController::class, 'index'])
            ->middleware('must.change.credentials');

        Route::get('sms-settings', [SmsSettingController::class, 'show'])
            ->middleware(['owner.only', 'must.change.credentials']);
        Route::put('sms-settings', [SmsSettingController::class, 'update'])
            ->middleware(['owner.only', 'must.change.credentials']);

        // Read is owner + manager (manager gets company name/logo only,
        // for the sidebar/header); update stays owner-only below.
        Route::get('branding', [BrandingController::class, 'show'])
            ->middleware('must.change.credentials');
        Route::put('branding', [BrandingController::class, 'update'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('settings', [SettingController::class, 'show'])
            ->middleware('must.change.credentials');
        Route::post('settings', [SettingController::class, 'update'])
            ->middleware(['owner.only', 'must.change.credentials']);

        Route::get('audit', [AuditController::class, 'index'])
            ->middleware(['owner.only', 'must.change.credentials']);

        // Notifications: the owner (Super Admin) lists owner-audience
        // rows across all their stores (store_id optional, id or slug);
        // a manager is forced to their own store and manager-audience
        // rows only. Mark-as-read enforces the same audience/ownership
        // in the controller, so managers can read their own too.
        Route::get('notifications', [NotificationController::class, 'index'])
            ->middleware('must.change.credentials');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead'])
            ->middleware('must.change.credentials');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
            ->middleware('must.change.credentials');

        Route::post('uploads', [UploadController::class, 'store'])
            ->middleware(['must.change.credentials', 'rate.limit:upload']);

        // Customer due collection: owner any of their stores, manager
        // only their own store's customers (enforced in controller).
        // Journal posts behind it; managers never see the ledger.
        Route::post('customers/{id}/due-payment', [DuePaymentController::class, 'customerDuePayment'])
            ->middleware('must.change.credentials');
        // Supplier due payment: owner only.
        Route::post('suppliers/{id}/payment', [DuePaymentController::class, 'supplierPayment'])
            ->middleware(['owner.only', 'must.change.credentials']);

        // Accounting (Journal Phase 1): owner-only, manager gets 403.
        Route::prefix('accounting')->middleware(['owner.only', 'must.change.credentials'])->group(function (): void {
            Route::get('accounts', [AccountingController::class, 'accounts']);
            Route::post('accounts', [AccountingController::class, 'storeAccount']);
            Route::patch('accounts/{id}', [AccountingController::class, 'updateAccount']);
            Route::get('journal', [AccountingController::class, 'journal']);
            Route::post('journal/manual', [AccountingController::class, 'manualEntry']);
            Route::post('journal/{id}/reverse', [AccountingController::class, 'reverseEntry']);
            Route::get('ledger', [AccountingController::class, 'ledger']);
            Route::get('cash-book', [AccountingController::class, 'cashBook']);
            Route::get('trial-balance', [AccountingController::class, 'trialBalance']);
            Route::get('profit-loss', [AccountingController::class, 'profitLoss']);
            Route::get('opening/suggest', [AccountingController::class, 'openingSuggest']);
            Route::post('opening', [AccountingController::class, 'openingStore']);
        });
    });
});

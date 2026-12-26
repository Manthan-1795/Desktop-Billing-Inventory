<?php

declare(strict_types=1);

use App\Controllers\AuditController;
use App\Controllers\AuthController;
use App\Controllers\BackupController;
use App\Controllers\CategoryController;
use App\Controllers\CustomerController;
use App\Controllers\DashboardController;
use App\Controllers\ExpenseController;
use App\Controllers\HealthController;
use App\Controllers\IdempotencyController;
use App\Controllers\InventoryController;
use App\Controllers\InvoiceController;
use App\Controllers\PaymentController;
use App\Controllers\ProductController;
use App\Controllers\PurchaseController;
use App\Controllers\ReportController;
use App\Controllers\ReturnController;
use App\Controllers\SettingsController;
use App\Controllers\SupplierController;
use App\Controllers\UnitController;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Routes\Router;
use App\Services\IdempotencyService;

return static function (Router $router): void {
    $healthController = new HealthController();
    $auditController = new AuditController();
    $idempotencyController = new IdempotencyController();
    $idempotencyService = new IdempotencyService();
    $dashboardController = new DashboardController();
    $categoryController = new CategoryController();
    $unitController = new UnitController();
    $productController = new ProductController();
    $inventoryController = new InventoryController();
    $customerController = new CustomerController();
    $supplierController = new SupplierController();
    $purchaseController = new PurchaseController();
    $invoiceController = new InvoiceController();
    $paymentController = new PaymentController();
    $returnController = new ReturnController();
    $expenseController = new ExpenseController();
    $reportController = new ReportController();
    $authController = new AuthController();
    $settingsController = new SettingsController();
    $backupController = new BackupController();

    // Backward-compatible Phase 2 health routes
    $router->get('/api/health', [$healthController, 'health']);
    $router->get('/api/health/database', [$healthController, 'database']);

    // Versioned API v1 routes
    $router->group('/api/v1', static function (Router $v1) use (
        $healthController,
        $auditController,
        $idempotencyController,
        $idempotencyService,
        $dashboardController,
        $categoryController,
        $unitController,
        $productController,
        $inventoryController,
        $customerController,
        $supplierController,
        $purchaseController,
        $invoiceController,
        $paymentController,
        $returnController,
        $expenseController,
        $reportController,
        $authController,
        $settingsController,
        $backupController
    ): void {
        $v1->get('/health', [$healthController, 'health']);
        $v1->get('/health/database', [$healthController, 'database']);

        // Public authentication endpoints (status, first-run admin setup, login)
        $v1->get('/auth/status', [$authController, 'status']);
        $v1->post('/auth/setup', [$authController, 'setup']);
        $v1->post('/auth/login', [$authController, 'login']);

        $auth = static function (callable $handler): callable {
            return static function (Request $request) use ($handler): void {
                AuthMiddleware::requireAuth($request);
                $handler($request);
            };
        };

        $idempotent = static function (callable $handler) use ($idempotencyService): callable {
            return static function (Request $request) use ($handler, $idempotencyService): void {
                AuthMiddleware::requireAuth($request);
                $idempotencyService->execute($request, $handler);
            };
        };

        $v1->get('/idempotency/{key}', $auth([$idempotencyController, 'show']));
        $v1->get('/audit-logs', $auth([$auditController, 'index']));

        $v1->post('/auth/logout', $auth([$authController, 'logout']));
        $v1->get('/dashboard', $auth([$dashboardController, 'index']));

        // Categories
        $v1->get('/categories', $auth([$categoryController, 'index']));
        $v1->post('/categories', $auth([$categoryController, 'store']));
        $v1->get('/categories/{id:\d+}', $auth([$categoryController, 'show']));
        $v1->put('/categories/{id:\d+}', $auth([$categoryController, 'update']));
        $v1->delete('/categories/{id:\d+}', $auth([$categoryController, 'destroy']));

        // Units
        $v1->get('/units', $auth([$unitController, 'index']));
        $v1->post('/units', $auth([$unitController, 'store']));
        $v1->put('/units/{id:\d+}', $auth([$unitController, 'update']));
        $v1->delete('/units/{id:\d+}', $auth([$unitController, 'destroy']));

        // Products
        $v1->get('/products', $auth([$productController, 'index']));
        $v1->get('/products/next-sku', $auth([$productController, 'nextSku']));
        $v1->get('/products/barcode/{code}', $auth([$productController, 'lookupByBarcode']));
        $v1->post('/products', $idempotent([$productController, 'store']));
        $v1->get('/products/{id:\d+}', $auth([$productController, 'show']));
        $v1->put('/products/{id:\d+}', $auth([$productController, 'update']));
        $v1->delete('/products/{id:\d+}', $auth([$productController, 'destroy']));
        $v1->patch('/products/{id:\d+}/status', $auth([$productController, 'updateStatus']));
        $v1->post('/products/{id:\d+}/duplicate', $auth([$productController, 'duplicate']));
        $v1->post('/products/{id:\d+}/image', $auth([$productController, 'uploadImage']));
        $v1->get('/products/{id:\d+}/image', $auth([$productController, 'getImage']));
        $v1->delete('/products/{id:\d+}/image', $auth([$productController, 'deleteImage']));
        $v1->get('/products/{id:\d+}/documents', $auth([$productController, 'listDocuments']));
        $v1->post('/products/{id:\d+}/documents', $auth([$productController, 'uploadDocument']));
        $v1->patch('/products/{id:\d+}/documents/{docId:\d+}', $auth([$productController, 'updateDocument']));
        $v1->post('/products/{id:\d+}/documents/{docId:\d+}/replace', $auth([$productController, 'replaceDocument']));
        $v1->get('/products/{id:\d+}/documents/{docId:\d+}/download', $auth([$productController, 'downloadDocument']));
        $v1->delete('/products/{id:\d+}/documents/{docId:\d+}', $auth([$productController, 'deleteDocument']));

        // Inventory & Stock Adjustments
        $v1->get('/inventory/summary', $auth([$inventoryController, 'summary']));
        $v1->get('/inventory/variants', $auth([$inventoryController, 'variants']));
        $v1->patch('/inventory/variants/{id:\d+}/min-stock', $auth([$inventoryController, 'updateVariantMinStock']));
        $v1->get('/inventory/movements', $auth([$inventoryController, 'movements']));
        $v1->get('/inventory/reconcile', $auth([$inventoryController, 'reconcile']));
        $v1->post('/inventory/adjustments', $idempotent([$inventoryController, 'storeAdjustment']));

        // Customers
        $v1->get('/customers', $auth([$customerController, 'index']));
        $v1->post('/customers', $auth([$customerController, 'store']));
        $v1->get('/customers/{id:\d+}', $auth([$customerController, 'show']));
        $v1->put('/customers/{id:\d+}', $auth([$customerController, 'update']));
        $v1->patch('/customers/{id:\d+}/status', $auth([$customerController, 'updateStatus']));

        // Suppliers
        $v1->get('/suppliers', $auth([$supplierController, 'index']));
        $v1->post('/suppliers', $auth([$supplierController, 'store']));
        $v1->get('/suppliers/{id:\d+}', $auth([$supplierController, 'show']));
        $v1->put('/suppliers/{id:\d+}', $auth([$supplierController, 'update']));
        $v1->patch('/suppliers/{id:\d+}/status', $auth([$supplierController, 'updateStatus']));

        // Purchases
        $v1->get('/purchases', $auth([$purchaseController, 'index']));
        $v1->post('/purchases', $idempotent([$purchaseController, 'store']));
        $v1->get('/purchases/{id:\d+}', $auth([$purchaseController, 'show']));
        $v1->put('/purchases/{id:\d+}', $auth([$purchaseController, 'update']));
        $v1->patch('/purchases/{id:\d+}/receive', $idempotent([$purchaseController, 'receive']));
        $v1->patch('/purchases/{id:\d+}/cancel', $idempotent([$purchaseController, 'cancel']));

        // Invoices & Billing
        $v1->get('/whatsapp/settings', $auth([$invoiceController, 'shareOptions']));
        $v1->post('/invoices/{id:\d+}/save-pdf', $auth([$invoiceController, 'refreshPdf']));
        $v1->post('/invoices/{id:\d+}/whatsapp/prepare', $auth([$invoiceController, 'prepareShare']));
        $v1->post('/invoices/{id:\d+}/whatsapp/copy-pdf', $auth([$invoiceController, 'copySharePdf']));
        $v1->get('/invoices', $auth([$invoiceController, 'index']));
        $v1->post('/invoices', $idempotent([$invoiceController, 'store']));
        $v1->get('/invoices/{id:\d+}', $auth([$invoiceController, 'show']));
        $v1->put('/invoices/{id:\d+}', $auth([$invoiceController, 'update']));
        $v1->patch('/invoices/{id:\d+}/finalize', $idempotent([$invoiceController, 'finalize']));
        $v1->patch('/invoices/{id:\d+}/cancel', $idempotent([$invoiceController, 'cancel']));
        $v1->get('/invoices/{id:\d+}/pdf', $auth([$invoiceController, 'pdf']));
        $v1->get('/invoices/{id:\d+}/print', $auth([$invoiceController, 'printHtml']));

        // Customer & Supplier Payments
        $v1->get('/payments', $auth([$paymentController, 'indexCustomer']));
        $v1->post('/payments', $idempotent([$paymentController, 'storeCustomer']));
        $v1->get('/payments/{id:\d+}', $auth([$paymentController, 'showCustomer']));
        $v1->patch('/payments/{id:\d+}/reverse', $idempotent([$paymentController, 'reverseCustomer']));

        $v1->get('/supplier-payments', $auth([$paymentController, 'indexSupplier']));
        $v1->post('/supplier-payments', $idempotent([$paymentController, 'storeSupplier']));
        $v1->get('/supplier-payments/{id:\d+}', $auth([$paymentController, 'showSupplier']));
        $v1->patch('/supplier-payments/{id:\d+}/reverse', $idempotent([$paymentController, 'reverseSupplier']));

        // Sales & Purchase Returns
        $v1->get('/return-sources', $auth([$returnController, 'sources']));
        $v1->get('/sales-returns', $auth([$returnController, 'indexSales']));
        $v1->post('/sales-returns', $idempotent([$returnController, 'storeSales']));
        $v1->get('/sales-returns/{id:\d+}', $auth([$returnController, 'showSales']));

        $v1->get('/purchase-returns', $auth([$returnController, 'indexPurchases']));
        $v1->post('/purchase-returns', $idempotent([$returnController, 'storePurchase']));
        $v1->get('/purchase-returns/{id:\d+}', $auth([$returnController, 'showPurchase']));

        // Expenses
        $v1->get('/expense-categories', $auth([$expenseController, 'categories']));
        $v1->get('/expenses', $auth([$expenseController, 'index']));
        $v1->post('/expenses', $idempotent([$expenseController, 'store']));
        $v1->get('/expenses/{id:\d+}', $auth([$expenseController, 'show']));
        $v1->put('/expenses/{id:\d+}', $auth([$expenseController, 'update']));

        // Reports & Analytics
        $v1->get('/reports/sales', $auth([$reportController, 'sales']));
        $v1->get('/reports/purchases', $auth([$reportController, 'purchases']));
        $v1->get('/reports/inventory', $auth([$reportController, 'inventory']));
        $v1->get('/reports/profit-loss', $auth([$reportController, 'profitLoss']));
        $v1->get('/reports/gst', $auth([$reportController, 'gst']));
        $v1->get('/reports/customer-outstanding', $auth([$reportController, 'customerOutstanding']));
        $v1->get('/reports/supplier-outstanding', $auth([$reportController, 'supplierOutstanding']));
        $v1->get('/reports/expenses', $auth([$reportController, 'expenses']));
        $v1->get('/reports/{type}/pdf', $auth([$reportController, 'exportPdf']));

        // Settings (Admin Protected writes; Business Profile readable by authenticated users)
        $v1->get('/settings/business-profile', $auth([$settingsController, 'getBusinessProfile']));
        $v1->get('/settings/company', $auth([$settingsController, 'getCompany']));
        $v1->put('/settings/company', $auth([$settingsController, 'updateCompany']));
        $v1->post('/settings/company/logo', $auth([$settingsController, 'uploadLogo']));
        $v1->get('/settings/company/logo', $auth([$settingsController, 'getLogo']));
        $v1->get('/settings/invoice', $auth([$settingsController, 'getInvoice']));
        $v1->put('/settings/invoice', $auth([$settingsController, 'updateInvoice']));
        $v1->get('/settings/application', $auth([$settingsController, 'getApplication']));
        $v1->put('/settings/application', $auth([$settingsController, 'updateApplication']));

        // Offline Database Backup & Restore (Admin Protected)
        $v1->get('/backup/history', $auth([$backupController, 'history']));
        $v1->post('/backup', $auth([$backupController, 'create']));
        $v1->post('/backup/inspect', $auth([$backupController, 'inspectUpload']));
        $v1->post('/backup/restore-upload', $auth([$backupController, 'restoreUpload']));
        $v1->get('/backup/{id}/download', $auth([$backupController, 'download']));
        $v1->get('/backup/{id}/bundle', $auth([$backupController, 'downloadBundle']));
        $v1->post('/backup/{id}/restore', $auth([$backupController, 'restore']));
        $v1->delete('/backup/{id}', $auth([$backupController, 'destroy']));
    });
};

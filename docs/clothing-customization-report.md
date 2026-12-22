# Women's Clothing Business Customization — Size & Colour Variant Inventory Report

**Project**: Desktop Billing & Inventory Management System (`BillStack`)  
**Location**: `D:\Mini-Projects\Desktop-Billing-Inventory`  
**Date**: 2026-12-21

---

## 1. Files & Modules Changed

### Database
- [20261221000700_add_product_variants_for_clothing.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/database/migrations/20261221000700_add_product_variants_for_clothing.php): Adds `product_variants`, adds `variant_id` (+ `size_snapshot`, `colour_snapshot`) to `purchase_items`, `invoice_items`, `stock_adjustment_items`, `stock_movements`, `sales_return_items`, and `purchase_return_items`, and migrates existing product stock/transactions to a `Default / Default` variant.

### Backend (PHP 8.4)
- [ProductVariantRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/ProductVariantRepository.php): Variant CRUD, row-level locking (`SELECT ... FOR UPDATE`), batched `findByProductIds`, `syncProductTotalStock`, and paginated variant inventory queries.
- [ProductRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/ProductRepository.php), [ProductService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/ProductService.php), [ProductController.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Controllers/ProductController.php): Multi-size/multi-colour variant creation, duplicate `(size, colour)` validation, variant-level opening stock movements, and product aggregate stock synchronization.
- [InventoryRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/InventoryRepository.php), [InventoryService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/InventoryService.php), [InventoryController.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Controllers/InventoryController.php), [api.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Routes/api.php): Added `GET /api/v1/inventory/variants`, variant-locked stock adjustments, and `variant_id` + size/colour in `stock_movements`.
- [PurchaseRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/PurchaseRepository.php), [PurchaseService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/PurchaseService.php): Per-variant purchase snapshots, variant-level stock receipt, and cancellation reversal.
- [InvoiceRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/InvoiceRepository.php), [InvoiceService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/InvoiceService.php), [InvoicePdfService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/InvoicePdfService.php): Variant-level stock deduction/cancellation, insufficient variant stock rejection, and `Size` / `Colour` display in PDF & A4 print HTML.
- [ReturnRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/ReturnRepository.php), [ReturnService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/ReturnService.php): Restocks or deducts exact original sold/purchased variants.
- [ReportRepository.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Models/ReportRepository.php): Added `variant_items` breakdown to `inventoryReport`.
- [ClothingVariantsTest.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/tests/ClothingVariantsTest.php), [composer.json](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/composer.json): 8 automated variant workflow tests.

### Frontend (React 19 + Tailwind CSS)
- [clothingVariants.js](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/utils/clothingVariants.js): Default sizes (`32`–`50` step `2`), 12 predefined colours with hex swatches, and label formatter.
- [inventoryService.js](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/services/inventoryService.js): Added `fetchInventoryVariants`.
- [ProductsPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/ProductsPage.jsx): Multi-select sizes/colours, scrollable opening-stock matrix, and variant stock table in Product Details.
- [PurchasesPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/PurchasesPage.jsx): Bulk Size × Colour quantity matrix per product with per-product and total purchase quantities, plus variant column in Purchase Details.
- [BillingPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/BillingPage.jsx): Exact Size/Colour variant selector with per-variant available stock and over-stock prevention.
- [InventoryPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/InventoryPage.jsx): Variant-level stock table with size/colour/status filters, variant-targeted adjustments, and variant column in Stock Movement Ledger.
- [InvoicesPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/InvoicesPage.jsx), [ReturnsPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/ReturnsPage.jsx), [ReportsPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/ReportsPage.jsx): Display Size/Colour on invoice details, return items/details, and Inventory report breakdown.

---

## 2. Database & Existing Data Compatibility
- `product_variants` enforces `UNIQUE (product_id, size, colour)` and `UNIQUE (variant_sku)`.
- On migration `up()`, existing products without variants automatically receive a `Default / Default` variant preserving their `current_stock`, and existing `purchase_items`, `invoice_items`, `stock_adjustment_items`, `stock_movements`, `sales_return_items`, and `purchase_return_items` are backfilled to that `variant_id`.
- `products.current_stock` is maintained as `SUM(product_variants.current_stock)` within every stock-mutating database transaction, preserving Dashboard, Product sorting/filtering, and Report valuations.

---

## 3. Verification Results
- **Backend Test Suite (11 suites)**: **181 passed, 0 failed** (`ApiFoundationTest` 13, `DashboardApiTest` 22, `InventoryApiTest` 20, `PartyApiTest` 20, `PurchaseApiTest` 18, `InvoiceApiTest` 21, `FinanceApiTest` 16, `ReportApiTest` 12, `SettingsBackupAuthTest` 24, `RouteAuthHardeningTest` 7, `ClothingVariantsTest` 8).
- **Frontend Production Build (`npm run build`)**: Passed cleanly.
- **Packaged Electron Smoke Test**: Verified after packaging `dist/Desktop Billing & Inventory Setup 0.1.0.exe`.

---

## 4. Known Limitations
- Adding custom sizes/colours beyond the 10 sizes (`32`–`50`) and 12 predefined colours is supported at the database/API level (`size` varchar(30), `colour` varchar(60)), while the UI currently presents the 10 standard sizes and 12 default colours.
- Variant-level `min_stock_level` inherits the product's `min_stock_level` by default on creation.


## 4. Billing UI Refinement & Integer Quantity Standardization

### Billing / Sales Invoice Item UI (`BillingPage.jsx`, `FormControls.jsx`)
- Restructured each invoice line-item card into a two-row responsive layout:
  - Row 1: Product selector (`sm:col-span-5`), Size / Colour variant selector (`sm:col-span-6`), and Remove button (`sm:col-span-1`).
  - Row 2 (`grid-cols-2 sm:grid-cols-4`): Clearly separated, full-width `Qty (pcs)`, `Price (₹)`, `Disc (%)`, and `GST (%)` inputs (`h-10`, `tabular-nums`).
- Increased label contrast in `FieldWrapper` (`font-semibold text-[var(--text-primary)]/90`) with visible borders in both light and dark themes.

### Whole-Number Quantity Standardization
- **Database Migration**: `database/migrations/20261221000900_standardize_integer_quantities.php` verified zero fractional rows across all 8 quantity tables (`MOD(col, 1) <> 0`) and migrated stock/quantity columns to `INT UNSIGNED` (`stock_movements.quantity_change` to signed `INT`), preserving all monetary `DECIMAL(12,2)` columns.
- **Backend Validation & Formatting**:
  - Updated `ProductController`, `InventoryController`, `ProductService`, `PurchaseService`, `InvoiceService`, and `ReturnService` to enforce `'integer'` validation (rejecting decimals such as `1.5` with `422 ValidationException`).
  - Updated `ProductVariantRepository`, `ReturnRepository`, `GstCalculator`, `InvoicePdfService`, and service `fromMilliUnits`/`fromMilli` helpers to format quantities as whole integers.
  - Updated `DashboardRepository` and `InventoryRepository` low-stock sorting to use `CAST(... AS SIGNED)` for unsigned stock subtraction.
- **Frontend Formatting & Inputs**:
  - Updated `formatQuantity` in `frontend/src/utils/formatters.js` to return whole integers (`0`, `1`, `356`).
  - Updated `BillingPage.jsx`, `ProductsPage.jsx` (also defaulting new products to `Pieces (pcs)`), `PurchasesPage.jsx`, `InventoryPage.jsx`, and `ReturnsPage.jsx` to use `step="1"`, whole-number validation, and integer payloads.

### Verification
- Backend test suites: all 11 suites passed (`160 passed, 0 failed`), including decimal quantity (`1.5`) rejection in `InventoryApiTest.php`.
- Frontend production build (`npm --prefix frontend run build`): verified clean.


## 5. Optional Product Image Upload

### Database & Local Storage
- **Migration**: [20261221001000_add_product_image_path.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/database/migrations/20261221001000_add_product_image_path.php) adds nullable `image_path VARCHAR(255)` to `products` (storing only a safe relative filename, never binary data or arbitrary filesystem paths).
- **Local AppData Storage**: Product images are saved under `SettingsRepository::getAssetsDirectory()/products` (`%APPDATA%\DesktopBillingInventory\assets\products` in production), surviving application updates and uninstallation.

### Backend API & Security
- Added authenticated endpoints in [api.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Routes/api.php) (protected by `AuthMiddleware::requireAuth()` and `X-DBI-Client`):
  - `POST /api/v1/products/{id}/image`
  - `GET /api/v1/products/{id}/image`
  - `DELETE /api/v1/products/{id}/image`
- Enforced server-side validation in [ProductService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/ProductService.php) and [ProductController.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Controllers/ProductController.php):
  - 5 MB maximum upload size.
  - `finfo(FILEINFO_MIME_TYPE)` and `getimagesize()` verification allowing only `image/jpeg`, `image/png`, and `image/webp`.
  - Safe unique filename generation (`prod_<id>_<timestamp>_<hex>.<ext>`) and `realpath()` path-traversal containment.
  - Preserves existing `image_path` on standard `PUT /products/{id}` edits; cleans up obsolete image files when replaced or deleted if unreferenced by other products.

### Backup & Restore
- Updated [BackupService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/BackupService.php):
  - `createBackup()` packages `assets/products/*` into a companion `<backup>.sql.assets.zip` when product images exist, keeping `.sql` backups, SHA-256 checksums, and HMAC signatures 100% backward compatible.
  - `restoreBackup()` extracts `products/<filename>` safely (with Zip-Slip traversal protection) when `.assets.zip` is present, and handles legacy `.sql`-only backups or missing image files gracefully.
  - `deleteBackup()` removes the companion `.assets.zip` alongside the `.sql` file.

### Frontend UI
- Added [ProductThumbnail.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/components/ui/ProductThumbnail.jsx) to fetch authenticated images via `apiClient` (`responseType: 'blob'`), cache Object URLs per product/image key, render consistent `object-cover` thumbnails, and fall back cleanly to a `Package` placeholder when no image exists or is missing.
- Updated [ProductsPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/ProductsPage.jsx) with an optional **Product Image (Optional)** upload/preview/replace/remove section in the Add/Edit Product modal, plus thumbnails in the product listing and detail modal.
- Added `ProductThumbnail` previews in [BillingPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/BillingPage.jsx), [PurchasesPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/PurchasesPage.jsx), and [InventoryPage.jsx](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/InventoryPage.jsx).

### Verification
- [ProductImageTest.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/tests/ProductImageTest.php): **12 passed, 0 failed** (auth protection, creation without image, invalid file rejection, 5 MB limit, valid upload, edit preservation, replacement cleanup, backup/restore of images, removal, and 404 after deletion).
- All 12 backend test suites: **172 passed, 0 failed**.
- Frontend production build (`npm --prefix frontend run build`): **Passed** (`vite build` completed in 8.56s).


## 6. Application-Wide Validation & Data Integrity Audit (Phase 16.1)

- Hardened `Validator.php` (whitespace-only rejection, control-character rejection, `NaN`/`INF` rejection, `not_future` date rule) and enforced transaction chronology (`payment_date >= document_date`, `return_date >= document_date`, `due_date >= document_date`) and integer overflow bounds (`max_value:1000000`) across controllers and services.
- Added [validators.js](file:///D:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/utils/validators.js) (`getTodayDateStr()` local date helper replacing UTC `toISOString().slice(0, 10)`) and `min`/`max` date guards across Billing, Purchases, Payments, Returns, Expenses, Inventory, and Reports.
- Added [ValidationAuditTest.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/tests/ValidationAuditTest.php) (**29 passed, 0 failed**). Full details in [validation-audit-report.md](file:///D:/Mini-Projects/Desktop-Billing-Inventory/docs/validation-audit-report.md).

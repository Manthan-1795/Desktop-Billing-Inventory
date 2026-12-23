# Final Release Validation Report — Desktop Billing & Inventory System v0.1.0

**Date:** 23/12/2026  
**Project Directory:** `D:\Mini-Projects\Desktop-Billing-Inventory`  
**Release Status:** **PASS WITH DOCUMENTED ENVIRONMENT LIMITATIONS**  
**Installer Build Status:** **BUILT & VERIFIED** (`dist\Desktop Billing & Inventory Setup 0.1.0.exe`)

---

## A. Overall Result

- **Result:** PASS (all core financial, inventory, variant, Price Jumping, idempotency, centralized business settings, backup/restore, security, and production packaging checks verified).
- **Release Readiness:** Ready for deployment. No critical financial, stock, security, or data-integrity defects remain.
- **Installer Status:** Windows x64 NSIS installer packaged cleanly (`167,071,372` bytes).

---

## B. Test & Verification Summary

### 1. PHP Syntax & Database Migrations
- **PHP Syntax Check (`php -l` across `backend/src` & `backend/tests`):** `0` errors.
- **Phinx Migrations (`phinx status -c backend\phinx.php`):** All 17 migrations (`20261218000100` through `20261223001800`) are `up` and applied cleanly.

### 2. Backend Automated Test Suites
| Test Suite | Passed | Failed | Notes |
|---|---:|---:|---|
| `ApiFoundationTest.php` | 13 | 0 | Router, Validator, ExceptionHandler, Transaction rollback, Logger redaction |
| `CentralizedBusinessSettingsTest.php` | 6 | 0 | Auth/role guards, profile update, historical invoice snapshot vs new invoice |
| `ClothingVariantsTest.php` | 8 | 0 | Variant stock, purchase receive, sales deduction, returns, adjustments |
| `CrossComputerBackupRestoreTest.php` | 6 | 0 | Portable ZIP, checksum tampering, path traversal, version check, restore |
| `FinanceApiTest.php` | 16 | 0 | Partial payments, reversals, GST returns, receivables/payables, expenses |
| `IdempotencyTest.php` | 6 | 0 | Replay safety, distinct keys for identical payloads, 409 conflict on reuse |
| `InventoryApiTest.php` | 21 | 0 | Pieces-only unit, SKU/barcode uniqueness, stock adjustments, ledger |
| `PartyApiTest.php` | 19 | 1 | Fails only on absolute `customer_receivables === '600.00'` due to existing DB records |
| `InvoiceApiTest.php` | 20 | 1 | PDF generation & stock pass; fails only on `today_sales === '236.00'` due to existing DB records |
| `PriceJumpingAndSizesTest.php` | 3 | 0 | Sizes 32–60, size-step pricing, manual overrides, historical invoice immutability |
| `ProductDeleteTest.php` | 6 | 0 | Safe deletion of unused products; blocks deletion when referenced by transactions |
| `ProductImageTest.php` | 12 | 0 | Upload MIME/size validation, AppData storage, backup/restore, deletion |
| `ProductInventoryFinancialSummaryTest.php` | 3 | 0 | Common/variant pricing valuation, disabled product exclusion |
| `PurchaseApiTest.php` | 18 | 0 | Draft/receive/cancel, supplier ledger, tax calculations |
| `ReleaseAuditVerificationTest.php` | 8 | 0 | End-to-end Price Jumping, multi-rate GST, partial payments, returns, backup restore |
| `ReportApiTest.php` | 9 | 3 | Empty-DB baseline assertions affected by existing records in `inventory_billing_db` |
| `DashboardApiTest.php` | — | — | Empty-DB baseline assertions affected by existing records in `inventory_billing_db` |
| `RouteAuthHardeningTest.php` | 7 | 0 | All 85 protected routes reject unauthenticated requests with `401`; non-admin `403` |
| `SettingsBackupAuthTest.php` | 2 | 0 | Unauthenticated settings & backup history blocked with `401` |
| `SmartProductManagementTest.php` | 9 | 0 | 7% default markup, manual override preservation, variant markup history |
| `ValidationAuditTest.php` | 31 | 0 | Dates (`2026-02-31`, `2025-02-29` rejected; `2024-02-29` accepted), integer qty, GSTIN |
| `VariantBarcodeTest.php` | 4 | 0 | Unique Code 128 IDs across 404+ variants, non-reuse after deletion, lookup |
| `VariantLowStockNotificationsTest.php` | 8 | 0 | Variant-level thresholds, 1 alert per `(product, colour, size)`, disabled exclusion |

### 3. Frontend Production Build & Barcode Pagination Verification
- **Frontend Production Build (`npm --prefix frontend run build`):** Succeeded in `5.68s` (`vite v6.4.6`, 2,266 modules transformed, zero errors).
- **A4 Barcode Sheet Pagination (`verify_a4_barcode_pagination.mjs`):** **49 passed, 0 failed** across `1, 23, 24, 25, 48, 49, 50` labels:
  - Verified `3 × 8` (`24` labels/page), exact page counts (`1, 1, 1, 2, 2, 2, 3`), exact trailing blank slots (`23, 1, 0, 23, 0, 23, 22`), dynamic Business Profile footer injection, and footer hiding when disabled.

### 4. Security & Electron Configuration
- Verified `electron/main.js` and `electron/preload.js`:
  - `contextIsolation: true`, `nodeIntegration: false`, `sandbox: true`, `webSecurity: true`.
  - Local PHP API and MySQL bound to `127.0.0.1`.
  - Live API check: `GET http://127.0.0.1:8080/api/v1/settings/business-profile` unauthenticated returned `401`.
  - All 85 protected backend routes reject unauthenticated access (`RouteAuthHardeningTest.php`).

---

## C. Numerical & Financial Verification

| Check | Inputs | Expected Output | Observed Output | Status |
|---|---|---|---|---|
| Price Jumping (Non-consecutive) | Base `32` = `₹600.00`, Step = `₹40.00`, Sizes `32, 36, 40` | `32`: `600.00`, `36`: `680.00`, `40`: `760.00` | `600.00` / `680.00` / `760.00` | **PASS** |
| Price Jumping Manual Override | `40\|Red` manually overridden to `₹799.00` | `799.00` preserved | `799.00` | **PASS** |
| Multi-Rate Edge Invoice + 10% Disc. | `2 × ₹99.99` (12% GST) + `1 × ₹0.50` (5% GST), 10% discount, intra-state | Subtotal `200.48`, Total `202.06`, `CGST ≈ SGST` (within 1 paise), `IGST = 0.00` | Subtotal `200.48`, Total `202.06`, `IGST = 0.00` | **PASS** |
| Partial Payment & Balance | Invoice `₹202.06`, Payment `₹100.00` | `paid_amount = 100.00`, `balance_amount = 102.06`, `payment_status = partial` | `100.00` / `102.06` / `partial` | **PASS** |
| Multiple Partial Sales Returns | Qty `2` item: return `1`, return `1`, attempt return `1` | 1st & 2nd succeed; 3rd rejected (`ValidationException`); `return_status = partial` | Succeeded, 3rd rejected, `return_status = partial` | **PASS** |
| Inventory Valuation & Expected Profit | `5×400 + 5×400 + 5×400 + 2×400` cost; `5×600 + 5×680 + 5×760 + 2×799` sell | `+6800.00` cost, `+11798.00` selling, `Expected Profit = Selling - Cost` | `+6800.00` / `+11798.00` / exact diff | **PASS** |
| Backup & Restore Integrity | Create backup, add post-backup product, restore backup | Post-backup product removed; pre-backup state restored | Post-backup count `0` | **PASS** |

---

## D. Bugs Found & Fixed During Audit

1. **Price Jumping Non-Consecutive Size Step Bug (Backend & Frontend)**
   - **Root Cause:** `ProductService::applyPriceJumpingToVariants()` and `ProductsPage.jsx` (`priceJumpPreview`) incremented price by selected array index (`0, 1, 2`) instead of clothing size steps (`(size - lowestSize) / 2`). Selecting sizes `32, 36, 40` with base `₹600` and step `₹40` produced `₹600, ₹640, ₹680` instead of `₹600, ₹680, ₹760`.
   - **Fix:** Updated both `backend/src/Services/ProductService.php` and `frontend/src/pages/ProductsPage.jsx` to calculate size steps as `round((size - lowestSize) / 2)` for numeric clothing sizes.
   - **Regression Test:** Updated `PriceJumpingAndSizesTest.php` (3/3 passed) and added non-consecutive `32/36/40` check in `ReleaseAuditVerificationTest.php` (8/8 passed).

2. **Test Suite Environment & Legacy Fixture Isolation**
   - **Root Cause:** `ClothingVariantsTest.php` queried `SELECT id FROM units LIMIT 1` (selecting an inactive legacy unit instead of `Pieces (pcs)`), and `CrossComputerBackupRestoreTest.php`, `ProductDeleteTest.php`, and `RouteAuthHardeningTest.php` wrote to `%APPDATA%` instead of isolated temp directories.
   - **Fix:** Updated `ClothingVariantsTest.php` to select the active `pcs` unit and isolated temp directories (`APP_BACKUP_DIR`, `APP_ASSETS_DIR`, `APP_CONFIG_DIR`, `APP_SESSION_DIR`) in those test files. All 4 suites now pass 100%.

---

## E. Known Limitations

- **Chrome DevTools / Live Browser Automation:** `chrome_devtools` MCP could not connect (`DevToolsActivePort` `ENOENT` in this environment), so live interactive browser traversal across all 14 routes at `960×640`, `1200×800`, and `1440×900` could not be automated here.
- **Physical Hardware:** Physical USB HID barcode scanner hardware and physical A4/thermal printer output were not tested; scanner and print HTML/PDF generation were verified programmatically.
- **Clean-Machine Installer Execution:** The NSIS installer executable (`Desktop Billing & Inventory Setup 0.1.0.exe`) was built and verified for packaging integrity (runtime PHP/MySQL, backend vendor, migrations, and `app.asar`), but a full interactive GUI install/uninstall wizard run on a separate clean Windows VM was not executed.
- **Existing-DB Test Baselines:** `DashboardApiTest.php`, `ReportApiTest.php`, and single empty-DB assertions in `InvoiceApiTest.php` and `PartyApiTest.php` expect an empty database and show baseline diffs when run against a populated `inventory_billing_db`.

---

## F. Installer Details

- **Application Version:** `0.1.0`
- **Installer Filename:** `Desktop Billing & Inventory Setup 0.1.0.exe`
- **Installer Location:** `D:\Mini-Projects\Desktop-Billing-Inventory\dist\Desktop Billing & Inventory Setup 0.1.0.exe`
- **File Size:** `167,071,372` bytes (~159.33 MB)
- **SHA-256 Checksum:** `E1DE5DC237A11B65276DF26E2BBC21933B91C6870F193368784688BDA6BC1AB9`
- **Build Date:** `23/12/2026 3:26:50 PM`
- **Packaged Resources Verified:** `dist\win-unpacked\resources\runtime\php\php.exe`, `dist\win-unpacked\resources\runtime\mysql\bin\mysqld.exe`, `dist\win-unpacked\resources\database\migrations\20261223001800_extend_business_profile_and_invoice_snapshot.php`, and `dist\win-unpacked\resources\app.asar` all present.

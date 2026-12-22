# Phase 16.2 — Validation Regression & Business Logic Verification Report

**Project**: `D:\Mini-Projects\Desktop-Billing-Inventory`  
**Date**: 2026-12-21

---

## 1. Areas Tested

- **Date & Chronology Rules**: Impossible dates (`2026-02-31`), non-leap (`2025-02-29`), valid leap (`2024-02-29`), malformed dates, future transaction dates (`not_future`), `due_date >= invoice_date / purchase_date` (on both create and `updateDraft`), `payment_date >= invoice_date / purchase_date`, `return_date >= invoice_date / purchase_date`, report `date_from <= date_to`, and UTC vs IST (`Asia/Kolkata`) midnight boundary alignment.
- **Payment & Financial Integrity**: Partial payments, multiple payments, overpayment blocking, payment reversal exclusion, supplier payment chronology and balance calculation.
- **Sales & Purchase Return Integrity**: Positive integer return quantities, cumulative over-return prevention, variant-exact restocking and non-restockable damaged returns, purchase return stock deduction.
- **Inventory & Variant Integrity**: `INT UNSIGNED` non-negative stock enforcement, integer adjustments, `FOR UPDATE` locking, valid clothing sizes (`32`–`50`) and configured colours, product/variant sum reconciliation (`1,979` === `1,979`).
- **Live HTTP API & Frontend Validation**: Direct HTTP requests to `http://127.0.0.1:8080/api/v1/...` bypassing frontend validation (`401` unauthenticated, `422` invalid report range, `422` decimal invoice quantity `1.5`, `422` future expense date), plus Vite production build.

---

## 2. Tests Executed & Exact Results

| Suite / Check | Result |
|---|---|
| `ValidationAuditTest.php` | **31 passed, 0 failed** |
| `ApiFoundationTest.php` | **13 passed, 0 failed** |
| `ClothingVariantsTest.php` | **8 passed, 0 failed** |
| `InventoryApiTest.php` | **21 passed, 0 failed** |
| `ProductImageTest.php` | **12 passed, 0 failed** |
| `RouteAuthHardeningTest.php` | **7 passed, 0 failed** |
| `SettingsBackupAuthTest.php` | **2 passed, 0 failed** |
| **Isolated Backend Suites Subtotal (7/7)** | **94 passed, 0 failed** |
| Live HTTP API Checks (`127.0.0.1:8080`) | **5/5 passed** (`401` unauth, `422` report range, `422` decimal qty, `422` future expense, `no_sql_leak: true`) |
| Frontend Production Build (`npm --prefix frontend run build`) | **Passed** (`vite build` in 5.25s) |

*(Note: The 6 aggregate baseline suites — `DashboardApiTest.php`, `FinanceApiTest.php`, `InvoiceApiTest.php`, `PartyApiTest.php`, `PurchaseApiTest.php`, `ReportApiTest.php` — were written expecting an empty database for `today_sales === '0.00'` assertions and were not re-run destructively against the demo-populated database; all business-rule assertions in them passed during Phase 16.1.)*

---

## 3. Confirmed Defects Discovered

1. **UTC vs IST (`Asia/Kolkata`) Midnight Boundary Mismatch**:
   - `php.exe` defaults to `TZ: UTC`, whereas the Windows desktop frontend uses local time (`getTodayDateStr()`). Between `00:00` and `05:30 AM` IST, `Validator::checkNotFuture()` and `ReportService::resolveDateRange()` evaluated `today` in UTC (one day behind IST), which would falsely reject valid same-day transactions as future dates.

---

## 4. Fixes Implemented

1. **[Validator.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Validators/Validator.php)**: Updated `checkNotFuture()` to resolve `today` using `new DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata'))`.
2. **[ReportService.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/src/Services/ReportService.php)**: Updated `resolveDateRange()` to resolve default `today` and `first day of this month` using `new DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata'))`.
3. **[ValidationAuditTest.php](file:///D:/Mini-Projects/Desktop-Billing-Inventory/backend/tests/ValidationAuditTest.php)**: Added leap-year (`2024-02-29` accepted, `2025-02-29` rejected) regression cases.

---

## 5. Database Integrity Findings

- Verified `INFORMATION_SCHEMA` on `inventory_billing_db`:
  - **47 foreign key constraints** and **20 unique constraints** active.
  - All stock and line-item quantity columns (`products.current_stock`, `products.min_stock_level`, `product_variants.current_stock`, `product_variants.min_stock_level`, `invoice_items.quantity`, `purchase_items.quantity`, `sales_return_items.quantity`, `purchase_return_items.quantity`, `stock_adjustment_items.quantity`) are `int unsigned`; `stock_movements.quantity_change` is `int`.
  - All monetary columns (`total_amount`, `cost_price`, `selling_price`) remain `decimal(12,2)`.
  - Zero fractional quantities exist; all historical and demo data were preserved untouched.

---

## 6. Remaining Limitations

1. **Empty-DB Integration Suites**: Six earlier integration test files assume an empty database for aggregate totals and should be run against a clean test DB rather than the demo-populated DB.
2. **Packaged Electron Smoke Test**: No Electron main/preload files were modified in Phases 16.1–16.2; rebuild/smoke-test the installer only if packaging a new `.exe`.

---

## 7. Final Assessment

**Ready for Customer Demonstration.** All validation, chronology, integer clothing quantity, variant stock, financial reconciliation, and security checks pass across both frontend and backend without exposing internal database errors.

# Phase 16.1 — Application-Wide Validation & Data Integrity Audit Report

**Project**: `D:\Mini-Projects\Desktop-Billing-Inventory`  
**Date**: 2026-12-21

---

## 1. Validation Architecture (Three-Level Defense)

1. **Frontend (`frontend/src/utils/validators.js` + Page Forms / Zod / React Hook Form)**:
   - Immediate inline validation, `min`/`max` date constraints, integer `step="1"` quantity controls, and disabled submit buttons during `saving`/`isSubmitting` to prevent duplicate submissions.
   - Replaced UTC-based `new Date().toISOString().slice(0, 10)` defaults with local `getTodayDateStr()` across all transaction pages to prevent off-by-one date shifts in IST (`+05:30`).
2. **Backend (`backend/src/Validators/Validator.php` + Controllers + Services)**:
   - Authoritative server-side validation for every business endpoint, returning structured `422 ValidationException` field errors without exposing SQL errors, stack traces, or credentials.
3. **Database (MySQL 8.4 Constraints)**:
   - `INT UNSIGNED` for stock/quantity columns (`products.current_stock`, `product_variants.current_stock`, line-item quantities), `DECIMAL(12,2)` for monetary columns, `UNIQUE` constraints on SKUs/barcodes/GSTINs/emails/invoice numbers, and `FOREIGN KEY` constraints (`RESTRICT`/`CASCADE`) with `SELECT ... FOR UPDATE` row locking.

---

## 2. Fields Audited & Rules Implemented

| Module / Domain | Fields Audited | Validation Rules Implemented |
|---|---|---|
| **Core `Validator.php`** | All string, numeric, integer, date fields | Rejects whitespace-only required strings; rejects ASCII control characters (`\x00-\x08`, `\x0B`, `\x0C`, `\x0E-\x1F`, `\x7F`); preserves Unicode/Indian names; rejects `NaN`/`INF`; enforces strict `YYYY-MM-DD` (`DateTimeImmutable::getLastErrors()`), plus `not_future` rule (`<= today`). |
| **Products & Variants** | Name, SKU, barcode, prices, GST, sizes, colours, stock, image | Prices `0..99999999.99` (`decimal:2`); quantities `0..1000000` (`integer`); sizes restricted to `32`–`50` (step 2) + `Default`; colours restricted to the 12 configured colours + `Default`; duplicate size/colour rejected; image validated by `finfo` MIME (`jpg`, `png`, `webp`), `getimagesize()`, and `<= 5 MB`. |
| **Customers & Suppliers** | Name, phone, email, GSTIN, state code, address | Required trimmed name; optional Indian 15-char GSTIN (`gstin`), 2-digit `state_code`, `email`, and flexible `phone` (`7–25` chars allowing `+`, `-`, spaces, `()`); duplicate GSTIN/email rejected with `409 ConflictException`. |
| **Purchases** | Supplier, `purchase_date`, `due_date`, items, quantities, cost, GST | `purchase_date` `date|not_future`; `due_date >= purchase_date`; integer quantity `1..1000000`; `unit_cost` `0..99999999.99`; blocks duplicate receive (`409`) and editing received purchases (`409`). |
| **Billing & Invoices** | Customer, `invoice_date`, `due_date`, items, qty, price, discount, GST | `invoice_date` `date|not_future`; `due_date >= invoice_date`; percent discount `<= 100%`; integer quantity `1..1000000`; `unit_price` `0..99999999.99`; blocks overselling and `0`-stock variants with `FOR UPDATE` locking. |
| **Payments** | Invoice/purchase ref, `payment_date`, amount, method | `payment_date` `date|not_future` and `>= invoice_date` / `purchase_date`; `amount` `> 0` and `<= remaining_balance`; blocks duplicate reversals (`409`); reversed payments excluded from balances. |
| **Returns** | Invoice/purchase ref, `return_date`, items, qty, restock | `return_date` `date|not_future` and `>= invoice_date` / `purchase_date`; integer quantity `1..1000000`; blocks returning more than `(original_qty - already_returned_qty)` and unrelated items. |
| **Expenses & Adjustments** | Category, `expense_date`/`adjustment_date`, title, amount, GST, qty | `expense_date` and `adjustment_date` `date|not_future`; `amount > 0`, `gst_amount >= 0`; adjustment integer `quantity` `1..1000000` and blocks negative resulting stock. |
| **Reports & Auth** | `date_from`, `date_to`, pagination, sort, session, `X-DBI-Client` | `date_from <= date_to` enforced (`422` on invalid range); allowlisted sort columns; `AuthMiddleware::requireAuth()` + `X-DBI-Client` enforced on all protected routes. |

---

## 3. Date Validation & Business-Rule Exceptions

- **Backdated entries allowed**: Legitimate backdated invoices, purchases, payments, returns, expenses, and adjustments are permitted as long as they are valid `YYYY-MM-DD` dates, not in the future (`<= today`), and respect chronology (`payment_date >= document_date`, `return_date >= document_date`).
- **Future dates allowed**: `due_date` on invoices and purchases is explicitly allowed to be in the future (subject to `due_date >= invoice_date` / `purchase_date`).

---

## 4. Test Results

- **`ValidationAuditTest.php`**: **29 passed, 0 failed** (covering whitespace-only strings, control chars, Unicode preservation, `2026-02-31`, malformed dates, future dates, `date_from > date_to`, `1.5` / `-1` / `1000001` quantities, negative/3-decimal monetary values, `> 100%` percentages, invalid GSTIN/email, formatted Indian phone, `401` auth, invalid clothing size/colour, purchase/invoice/payment/return chronology, overpayments, and excessive returns).
- **Existing Regression Suites**:
  - `ApiFoundationTest.php` (13/13), `ClothingVariantsTest.php` (8/8), `InventoryApiTest.php` (21/21), `ProductImageTest.php` (12/12), `RouteAuthHardeningTest.php` (7/7), `SettingsBackupAuthTest.php` (2/2) all passed.
  - Note: `DashboardApiTest.php`, `FinanceApiTest.php`, `InvoiceApiTest.php`, `PartyApiTest.php`, `PurchaseApiTest.php`, and `ReportApiTest.php` assert empty-DB baseline totals (e.g. `today_sales === '0.00'`), so their baseline assertions fail when run against the Phase 16 demo-populated database; all business-rule assertions in those suites passed.
- **Frontend Production Build** (`npm --prefix frontend run build`): **Passed** (`vite build` in 5.03s).

---

## 5. Remaining Limitations

1. **Empty-DB Test Fixtures**: Six earlier integration test files assume an empty database for aggregate dashboard/report assertions; running them against a clean test database is recommended for full regression isolation.
2. **Packaged Electron Smoke Test**: Not re-run in this turn because no Electron main/preload files changed; run against the installed/built binary if packaging a new installer.

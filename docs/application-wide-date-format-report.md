# Application-Wide Date Format Standardization Report (`DD/MM/YYYY`)

## 1. Summary

All user-facing date displays, date-input controls, timestamps, charts, and generated PDF documents across the Desktop Billing & Inventory application have been standardized to **`DD/MM/YYYY`** (e.g., `22/12/2026`), while keeping database storage and API payloads in `YYYY-MM-DD` without timezone-related date shifts.

---

## 2. Modified Files

| File | Changes |
|---|---|
| `frontend/src/utils/formatters.js` | Updated `formatDate()` to output `DD/MM/YYYY` directly from `YYYY-MM-DD` / ISO strings without timezone day-shifts; added `formatDateTime()` outputting `DD/MM/YYYY, HH:MM(:SS)`. |
| `frontend/src/utils/validators.js` | Added `formatIsoToDisplayDate()`, `parseDisplayDateToIso()`, and `isValidDisplayDate()` with strict calendar validation (e.g., rejects `31/02/2026`, `29/02/2025`, `32/01/2026`). |
| `frontend/src/components/ui/FormControls.jsx` | Enhanced `Input` (`type="date"`) with `DateInputField`: displays `DD/MM/YYYY`, uses `DD/MM/YYYY` placeholder, supports manual entry, includes a calendar picker button, validates invalid dates inline, and emits `YYYY-MM-DD` to parent forms/filters. |
| `frontend/src/components/ProductDocumentsPanel.jsx` | Replaced raw `.slice(0, 10)` date display with `formatDate(doc.created_at)`. |
| `frontend/src/pages/DashboardPage.jsx` | Updated Sales Trend chart `XAxis` tick formatter and `ChartTooltip` to format `YYYY-MM-DD` dates via `formatDate()`. |
| `frontend/src/pages/InventoryPage.jsx` | Formatted `Stock Movement Ledger` `created_at` column using `formatDateTime()`. |
| `frontend/src/pages/ProductsPage.jsx` | Formatted `Product Price History` and `Recent Stock Movements` `created_at` columns using `formatDateTime()`. |
| `frontend/src/pages/PurchasesPage.jsx` | Formatted `Related Stock Movements` `created_at` column using `formatDateTime()`. |
| `frontend/src/pages/ReportsPage.jsx` | Formatted `Sales Trend` chart `XAxis` and `RechartsTooltip` `period_key` values via `formatDate()` when `YYYY-MM-DD`. |
| `frontend/src/pages/SettingsPage.jsx` | Standardized `appPrefs.date_format` default and dropdown to `DD/MM/YYYY (22/12/2026)` and formatted backup `created_at` via `formatDateTime()`. |
| `backend/src/Services/InvoicePdfService.php` | Added `$fmtDate` helper to format `invoice_date`, `due_date`, and `payment_date` as `DD/MM/YYYY` in generated invoice PDFs. |
| `backend/src/Controllers/ReportController.php` | Formatted report PDF period (`date_from`, `date_to`, `As of` date) and offline generation timestamp as `DD/MM/YYYY`. |

---

## 3. Affected Screens

Because all date inputs use `<Input type="date" />` from `FormControls.jsx` and all date columns use `formatDate()` / `formatDateTime()` from `formatters.js`, the `DD/MM/YYYY` standard now applies consistently across:
- Dashboard (KPIs, Sales Trend chart, Recent Invoices, Recent Purchases)
- Products (Product Details price history & stock movements, Product Documents upload dates)
- Inventory (Stock Movement Ledger date-range filters, Adjustment Date input, movement timestamps)
- Billing / Sales (Invoice Date & Due Date inputs)
- Invoices (Date-range filters, invoice table dates, PDF export)
- Purchases (Date-range filters, Purchase Date & Due Date inputs, detail modal & stock movements)
- Returns (Sales & Purchase Return Date inputs, return list dates)
- Payments (Customer & Supplier Payment Date inputs, payment table dates)
- Expenses (Date-range filters, Expense Date input, expense table dates)
- Customers & Suppliers (Transaction/ledger dates)
- Reports (Start Date & End Date filters, daily trend chart, sales/purchase date columns, PDF export)
- Settings (Date Format preference, Backup History timestamps)

---

## 4. Verification Results

1. **Frontend Production Build**
   - `npm --prefix frontend run build`: Passed (`✓ built in 5.78s`).

2. **Date Utility Unit Tests (`test-date-utils.mjs`)**
   - `17 assertions OK`: Verified `formatDate`, `formatDateTime`, `formatIsoToDisplayDate`, `parseDisplayDateToIso`, leap year `29/02/2024`, month/year boundaries (`01/01/2026`, `31/12/2026`), and rejection of `31/02/2026`, `29/02/2025`, `32/01/2026`, and `15/13/2026`.

3. **Backend Regression Tests**
   - `php backend/tests/ValidationAuditTest.php`: **31 passed, 0 failed**.
   - `php backend/tests/InvoiceApiTest.php`: **21 passed, 0 failed**.
   - `php backend/tests/ReportApiTest.php`: **12 passed, 0 failed**.

4. **Electron Desktop Verification (`BrowserWindow` via CDP)**
   - **Billing / Sales**: Initial Invoice Date displayed as `22/12/2026` with `DD/MM/YYYY` placeholder; manual entry of `31/02/2026` triggered inline validation error (`Invalid date. Use DD/MM/YYYY`); entering `20/12/2026` cleared the error.
   - **Reports**: Date-range inputs displayed as `01/12/2026` and `22/12/2026`.
   - **Dashboard & Invoices**: Zero `YYYY-MM-DD` ISO date leaks detected in visible UI text.
   - **Themes**: Light and dark themes verified (`darkActive: true`).

---

## 5. Remaining Exceptions

- **CSV Export Filenames**: Exported CSV filenames in `ReportsPage.jsx` (e.g., `sales-by-product-2026-12-01-to-2026-12-22.csv`) retain `YYYY-MM-DD` for clean filesystem sorting.
- **Database & API Contracts**: Database columns and JSON API payloads remain `YYYY-MM-DD` per data-integrity rules.

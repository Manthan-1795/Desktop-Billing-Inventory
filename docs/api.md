# PHP REST API Architecture & Foundation (Phase 4)

## 1. Directory Structure (`backend/src/`)

- `Config/` — Environment loading (`Env.php`) and centralized PDO + transaction helper (`Database.php`)
- `Controllers/` — HTTP handlers receiving `Request` and returning `JsonResponse`
- `Exceptions/` — `HttpException`, `BadRequestException`, `NotFoundException`, `MethodNotAllowedException`, `ValidationException`, and `ExceptionHandler`
- `Helpers/` — `Logger` writing redacted, timestamped logs outside the app directory (`%APPDATA%\DesktopBillingInventory\logs`)
- `Http/` — `Request` parser (JSON body, Content-Type check, query/route params, headers)
- `Middleware/` — `CorsMiddleware` restricting origins to localhost/127.0.0.1
- `Models/` — `BaseRepository` with prepared-statement helpers
- `Routes/` — `Router` (`GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `group()`, `{param}`, 404/405) and `api.php`
- `Services/` — `JsonResponse` and future domain services
- `Validators/` — `Validator` supporting backend rules compatible with MySQL `DECIMAL` precision

---

## 2. Routing & Prefixes

- Health endpoints remain backward-compatible at `/api/health` and `/api/health/database`, and are also exposed under `/api/v1/health` and `/api/v1/health/database`.
- All future business endpoints must be registered inside `$router->group('/api/v1', ...)` in `backend/src/Routes/api.php`.
- Unmatched paths return HTTP `404`. Matched paths with an unsupported HTTP verb return HTTP `405` with an `Allow` header.

---

## 3. Request, Response & Error Format

**Success (`2xx`)**:
```json
{
  "success": true,
  "message": "Operation completed successfully.",
  "data": {}
}
```

**Error (`4xx` / `5xx`)**:
```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": {
    "quantity": ["The quantity field must be greater than zero."]
  }
}
```

`ExceptionHandler` catches all `Throwable` errors, logs `5xx` and `PDOException` details via `Logger`, and never exposes stack traces, SQL, or credentials to the client.

---

## 4. Validation Usage

```php
use App\Validators\Validator;

$validated = Validator::validate($request->all(), [
    'name' => 'required|string|min:2|max:150',
    'selling_price' => 'required|decimal:2|min_value:0',
    'quantity' => 'required|decimal:3|positive',
    'email' => 'nullable|email|max:150',
    'invoice_date' => 'required|date',
    'supply_type' => 'required|in:intra_state,inter_state',
]);
```

If validation fails, `Validator::validate()` throws `ValidationException` (HTTP `422`).

---

## 5. Logging

`Logger::info()`, `Logger::warning()`, and `Logger::error()` append daily log files (`app-YYYY-MM-DD.log`) in `%APPDATA%\DesktopBillingInventory\logs` (or `APP_LOG_DIR` when configured). Sensitive keys (`password`, `password_hash`, `pass`, `db_pass`, `token`, `secret`, `authorization`, `api_key`) are automatically replaced with `[REDACTED]`.

---

## 6. Adding a New Endpoint (Example)

1. **Create a Controller** in `backend/src/Controllers/ExampleController.php`:
```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Http\Request;
use App\Services\JsonResponse;
use App\Validators\Validator;
use PDO;

final class ExampleController
{
    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'title' => 'required|string|max:120',
            'amount' => 'required|decimal:2|positive',
        ]);

        $result = Database::transaction(static function (PDO $pdo) use ($data): array {
            // Execute prepared statements here; any thrown exception rolls back automatically.
            return $data;
        });

        JsonResponse::success('Created successfully.', $result, 201);
    }
}
```

2. **Register the Route** in `backend/src/Routes/api.php`:
```php
$router->group('/api/v1', static function (Router $v1): void {
    $v1->post('/examples', [new ExampleController(), 'store']);
});
```


---

## 7. Dashboard Endpoint (Phase 6)

### `GET /api/v1/dashboard`

Retrieves real-time business summaries, sales trend series, low-stock alerts, and recent sales/purchase activity.

**Query Parameters**:
- `range` (optional, default `7d`): One of `7d` (last 7 days), `30d` (last 30 days), `month` (current calendar month), `year` (current calendar year grouped by month). Invalid values return HTTP `422`.

**Financial Calculation Rules**:
1. **Today's Sales & Invoice Count**: Sum of `invoices.total_amount` and count of `invoices` where `status = 'finalized'` and `invoice_date = CURDATE()`. Draft and cancelled invoices are excluded.
2. **Monthly Sales**: Sum of `invoices.total_amount` where `status = 'finalized'` and `invoice_date` falls within the current calendar month.
3. **Monthly Purchases**: Sum of `purchases.total_amount` where `status = 'received'` and `purchase_date` falls within the current calendar month.
4. **Customer Receivables**: Sum of `GREATEST(invoices.total_amount - COALESCE(SUM(completed payments), 0), 0)` across all `finalized` invoices, preventing double counting.
5. **Supplier Payables**: Sum of `GREATEST(purchases.total_amount - COALESCE(SUM(completed supplier_payments), 0), 0)` across all `received` purchases.
6. **Low-Stock Products**: Active products where `min_stock_level > 0` and `current_stock <= min_stock_level`.

**Example Response (`200 OK`)**:
```json
{
  "success": true,
  "message": "Dashboard summary retrieved.",
  "data": {
    "currency": { "code": "INR", "symbol": "₹", "locale": "en-IN" },
    "range": "7d",
    "summary": {
      "today_sales": "0.00",
      "today_invoice_count": 0,
      "month_sales": "0.00",
      "month_purchases": "0.00",
      "customer_receivables": "0.00",
      "supplier_payables": "0.00"
    },
    "sales_trend": [
      { "date": "2026-12-12", "label": "12 Dec", "total_sales": 0, "invoice_count": 0 }
    ],
    "low_stock_products": [],
    "recent_sales": [],
    "recent_purchases": []
  }
}
```


---

## 8. Categories, Units, Products & Inventory Endpoints (Phase 7)

### Categories
- `GET /api/v1/categories` (`?search=`, `?is_active=0|1`) — Lists categories with `product_count`.
- `POST /api/v1/categories` — Creates a category (`409` on duplicate name).
- `GET /api/v1/categories/{id}` — Retrieves a single category.
- `PUT /api/v1/categories/{id}` — Updates a category.
- `DELETE /api/v1/categories/{id}` — Deletes an unreferenced category (`409` if referenced by products).

### Units
- `GET /api/v1/units` (`?is_active=0|1`) — Lists units with `product_count`.
- `POST /api/v1/units` — Creates a unit (`409` on duplicate name or `short_name`).
- `PUT /api/v1/units/{id}` — Updates a unit.
- `DELETE /api/v1/units/{id}` — Deletes an unreferenced unit (`409` if referenced by products).

### Products
- `GET /api/v1/products` (`?page=`, `?per_page=`, `?search=`, `?category_id=`, `?stock_status=all|in_stock|low_stock|out_of_stock`, `?is_active=all|0|1`, `?sort_by=`, `?sort_dir=`)
- `POST /api/v1/products` — Creates a product inside a DB transaction; if `opening_stock > 0`, records an `opening` entry in `stock_movements`.
- `GET /api/v1/products/{id}` — Returns product details plus 10 latest `recent_movements`.
- `PUT /api/v1/products/{id}` — Updates product metadata/pricing (`opening_stock` and `current_stock` cannot be edited here).
- `PATCH /api/v1/products/{id}/status` — Activates or deactivates a product.

### Inventory & Stock Adjustments
- `GET /api/v1/inventory/summary` — Returns stock metrics (`total_products`, `low_stock_count`, `out_of_stock_count`, `total_stock_value`) and alert products.
- `GET /api/v1/inventory/movements` (`?page=`, `?per_page=`, `?product_id=`, `?movement_type=`, `?date_from=`, `?date_to=`, `?search=`)
- `POST /api/v1/inventory/adjustments` — Executes inside `Database::transaction()` with `SELECT ... FOR UPDATE` row locking on `products`, prevents negative stock, inserts `stock_adjustments` + `stock_adjustment_items`, updates `products.current_stock`, and appends to `stock_movements` (`adjustment_in` / `adjustment_out`).


---

## 9. Customers & Suppliers Endpoints (Phase 8)

### Customers
- `GET /api/v1/customers` (`?page=`, `?per_page=`, `?search=`, `?is_active=all|0|1`, `?sort_by=name|created_at|outstanding_balance`, `?sort_dir=asc|desc`)
- `POST /api/v1/customers` — Creates a customer (`409` on duplicate GSTIN or email).
- `GET /api/v1/customers/{id}` — Returns customer details, `outstanding_balance`, `recent_invoices` (5), and `recent_payments` (5).
- `PUT /api/v1/customers/{id}` — Updates customer fields.
- `PATCH /api/v1/customers/{id}/status` — Activates or deactivates a customer (preserves history).

### Suppliers
- `GET /api/v1/suppliers` (`?page=`, `?per_page=`, `?search=`, `?is_active=all|0|1`, `?sort_by=name|created_at|outstanding_balance`, `?sort_dir=asc|desc`)
- `POST /api/v1/suppliers` — Creates a supplier (`409` on duplicate GSTIN or email).
- `GET /api/v1/suppliers/{id}` — Returns supplier details, `outstanding_balance`, `recent_purchases` (5), and `recent_payments` (5).
- `PUT /api/v1/suppliers/{id}` — Updates supplier fields.
- `PATCH /api/v1/suppliers/{id}/status` — Activates or deactivates a supplier (preserves history).

### Validation & Outstanding Balance Rules
- `gstin`: 15-character Indian GSTIN format when supplied (`^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$`).
- `state_code`: 2-digit numeric state code when supplied.
- `phone`: 7–25 characters (`[0-9+\-\s()]`).
- Outstanding balances are computed in a single aggregated SQL join (`GREATEST(total_amount - COALESCE(completed_payments, 0), 0)`), excluding `draft`/`cancelled` documents and `reversed` payments, and never returning negative values. Sales/purchase return credit adjustments will be incorporated in Phase 11.


---

## 10. Purchase Management Endpoints (Phase 9)

### Endpoints (`/api/v1/purchases`)
- `GET /api/v1/purchases` (`?page=`, `?per_page=`, `?search=`, `?supplier_id=`, `?status=all|draft|received|cancelled`, `?date_from=`, `?date_to=`, `?sort_by=`, `?sort_dir=`)
- `POST /api/v1/purchases` — Creates a `draft` or `received` purchase. Authoritative GST totals are calculated in PHP via `GstCalculator`.
- `GET /api/v1/purchases/{id}` — Returns purchase header, supplier snapshot, `items`, and `stock_movements`.
- `PUT /api/v1/purchases/{id}` — Updates a `draft` purchase (`409` if `received` or `cancelled`).
- `PATCH /api/v1/purchases/{id}/receive` — Locks purchase (`FOR UPDATE`) and products (`FOR UPDATE`), transitions `draft` -> `received`, increases `products.current_stock`, and appends `stock_movements` (`movement_type = 'purchase'`). Rejects duplicate receiving (`409`).
- `PATCH /api/v1/purchases/{id}/cancel` — Cancels a `draft`, or reverses stock for a `received` purchase (if no completed payments/returns exist and stock does not go negative) by appending `purchase_cancel` rows in `stock_movements`.

### GST & Rounding Rules
- Intra-state splits GST 50/50 into CGST and SGST (paise-accurate `HALF_UP`, `sgst = total_tax - cgst`).
- Inter-state applies full IGST.
- Non-taxable (`exempt`, `zero_rated`, `non_gst`) items force `gst_rate = 0.00`.
- Tax-inclusive items extract `taxable = round(net / (1 + rate/100))` and `tax = net - taxable`.


---

## 11. Sales Billing, Invoices, PDF & Printing (Phase 10)

### Endpoints (`/api/v1/invoices`)
- `GET /api/v1/invoices` (`?page=`, `?per_page=`, `?search=`, `?customer_id=`, `?status=all|draft|finalized|cancelled`, `?payment_status=all|unpaid|partial|paid`, `?date_from=`, `?date_to=`, `?sort_by=`, `?sort_dir=`)
- `POST /api/v1/invoices` — Creates a `draft` (`DRF-...`) or `finalized` (`INV-XXXXX`) invoice. Supports walk-in (`customer_id: null`), item discounts, invoice-level `flat`/`percent` discounts, and `auto_round_off`.
- `GET /api/v1/invoices/{id}` — Returns invoice header, snapshots, `items`, `stock_movements`, and `payments`.
- `PUT /api/v1/invoices/{id}` — Updates a `draft` invoice (`409` if `finalized` or `cancelled`).
- `PATCH /api/v1/invoices/{id}/finalize` — Locks invoice (`FOR UPDATE`), locks `invoice_settings` (`FOR UPDATE`) to assign `INV-XXXXX`, locks products in ascending `product_id` order (`FOR UPDATE`), verifies stock (`422` if insufficient), deducts stock, and appends `sale` rows in `stock_movements`.
- `PATCH /api/v1/invoices/{id}/cancel` — Cancels a `draft`, or restores stock for a `finalized` invoice (if no completed payments/returns exist) by appending `invoice_cancel` rows in `stock_movements`.
- `GET /api/v1/invoices/{id}/pdf` (`?download=1`) — Generates an offline A4 PDF via Dompdf (`isRemoteEnabled = false`), stores it in `%APPDATA%\DesktopBillingInventory\invoices` (or `APP_PDF_DIR`) with sanitized filename, and streams `application/pdf`.
- `GET /api/v1/invoices/{id}/print` — Returns the offline A4 HTML print view used by Electron's `window.desktopApp.printInvoice(id)` IPC handler.


---

## 12. Payments, Returns & Expenses (Phase 11)

### Customer & Supplier Payments
- `GET /api/v1/payments`, `POST /api/v1/payments`, `GET /api/v1/payments/{id}`, `PATCH /api/v1/payments/{id}/reverse`
- `GET /api/v1/supplier-payments`, `POST /api/v1/supplier-payments`, `GET /api/v1/supplier-payments/{id}`, `PATCH /api/v1/supplier-payments/{id}/reverse`
- Supports partial & multiple payments against `finalized` invoices / `received` purchases, prevents overpayment (`422`), and reverses payments via `status = 'reversed'` (never deleted).

### Sales & Purchase Returns
- `GET /api/v1/sales-returns`, `POST /api/v1/sales-returns`, `GET /api/v1/sales-returns/{id}`
- `GET /api/v1/purchase-returns`, `POST /api/v1/purchase-returns`, `GET /api/v1/purchase-returns/{id}`
- Computes proportional GST/discounts from original `invoice_items` / `purchase_items` snapshots, prevents over-returning (`422`), supports `restock: true|false` on sales returns (damaged/non-restockable goods do not increase sellable stock), deducts stock with `FOR UPDATE` on purchase returns (preventing negative stock), and updates `invoices`/`purchases` and Dashboard balances.

### Expenses
- `GET /api/v1/expense-categories`
- `GET /api/v1/expenses`, `POST /api/v1/expenses`, `GET /api/v1/expenses/{id}`, `PUT /api/v1/expenses/{id}`


---

## 13. Reports & Analytics (Phase 12)

### Endpoints (`/api/v1/reports`)
- `GET /api/v1/reports/sales` (`?date_from=`, `?date_to=`, `?group_by=day|week|month`, `?page=`, `?per_page=`, `?search=`)
- `GET /api/v1/reports/purchases` (`?date_from=`, `?date_to=`, `?group_by=day|week|month`, `?page=`, `?per_page=`, `?search=`)
- `GET /api/v1/reports/inventory` (`?category_id=`, `?search=`, `?date_from=`, `?date_to=`, `?page=`, `?per_page=`)
- `GET /api/v1/reports/profit-loss` (`?date_from=`, `?date_to=`)
- `GET /api/v1/reports/gst` (`?date_from=`, `?date_to=`)
- `GET /api/v1/reports/customer-outstanding` (`?search=`, `?page=`, `?per_page=`)
- `GET /api/v1/reports/supplier-outstanding` (`?search=`, `?page=`, `?per_page=`)
- `GET /api/v1/reports/expenses` (`?date_from=`, `?date_to=`, `?group_by=day|month`, `?expense_category_id=`)
- `GET /api/v1/reports/{type}/pdf` — Offline A4 PDF summary export via Dompdf.


---

## 14. Authentication, Settings & Backup/Restore (Phase 13)

### Local Authentication (`/api/v1/auth`)
- `GET /api/v1/auth/status` — Returns `{ needs_setup, authenticated, user }`.
- `POST /api/v1/auth/setup` — First-run administrator setup (`409` if any user already exists).
- `POST /api/v1/auth/login` — Verifies credentials via `password_verify()` and issues a 12-hour local session token (`%APPDATA%\DesktopBillingInventory\sessions`).
- `POST /api/v1/auth/logout` — Invalidates the active session token.

### Settings (`/api/v1/settings`, Admin Protected)
- `GET/PUT /api/v1/settings/company`
- `POST/GET /api/v1/settings/company/logo` (PNG/JPEG/WebP, max 2 MB, stored in `%APPDATA%\DesktopBillingInventory\assets`)
- `GET/PUT /api/v1/settings/invoice` (updates prefixes/padding/terms/bank details without resetting `next_*_number` counters)
- `GET/PUT /api/v1/settings/application` (stored in `%APPDATA%\DesktopBillingInventory\config\app_preferences.json`)

### Backup & Restore (`/api/v1/backup`, Admin Protected)
- `GET /api/v1/backup/history`
- `POST /api/v1/backup`
- `GET /api/v1/backup/{id}/download`
- `POST /api/v1/backup/{id}/restore` (requires `{ "confirm": true }`, validates SHA-256 checksum & disallowed SQL, creates automatic `pre_restore_*.sql` backup, and verifies integrity)
- `DELETE /api/v1/backup/{id}`

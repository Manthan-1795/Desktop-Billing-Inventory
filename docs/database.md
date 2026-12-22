# Database Architecture & Schema Documentation (Phase 3)

## 1. Overview

- **Engine**: MySQL 8.4 LTS (`InnoDB`, `utf8mb4` / `utf8mb4_unicode_ci`)
- **Database Name**: `inventory_billing_db`
- **Migration & Seeding Tool**: Phinx (`robmorgan/phinx`) configured via `backend/phinx.php`
- **Runtime Driver**: PHP 8.4 PDO (`PDO::ATTR_EMULATE_PREPARES => false`, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`)

### Security & Access Control
- The application **does not** use the MySQL `root` account for normal operations.
- A dedicated application account (`billing_app@127.0.0.1` and `billing_app@localhost`) is granted privileges scoped strictly to `inventory_billing_db.*` (`SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES`).
- Credentials are stored only in `backend/.env` (ignored by Git). `backend/.env.example` contains placeholders only.

---

## 2. Entity-Relationship Diagram

```mermaid
erDiagram
    roles ||--o{ users : "has"
    users ||--o{ audit_logs : "records"
    users ||--o{ company_settings : "updates"
    users ||--o{ invoice_settings : "updates"

    categories ||--o{ products : "categorizes"
    units ||--o{ products : "measures"

    customers ||--o{ invoices : "billed_to"
    customers ||--o{ payments : "pays"
    customers ||--o{ sales_returns : "returns"

    suppliers ||--o{ purchases : "supplies"
    suppliers ||--o{ supplier_payments : "paid_to"
    suppliers ||--o{ purchase_returns : "receives_return"

    invoices ||--|{ invoice_items : "contains"
    invoices ||--o{ payments : "settled_by"
    invoices ||--o{ sales_returns : "returned_via"
    products ||--o{ invoice_items : "referenced_in"
    sales_returns ||--|{ sales_return_items : "contains"
    invoice_items ||--o{ sales_return_items : "reverses"

    purchases ||--|{ purchase_items : "contains"
    purchases ||--o{ supplier_payments : "settled_by"
    purchases ||--o{ purchase_returns : "returned_via"
    products ||--o{ purchase_items : "referenced_in"
    purchase_returns ||--|{ purchase_return_items : "contains"
    purchase_items ||--o{ purchase_return_items : "reverses"

    stock_adjustments ||--|{ stock_adjustment_items : "contains"
    products ||--o{ stock_adjustment_items : "adjusted_in"
    products ||--o{ stock_movements : "ledger"

    expense_categories ||--o{ expenses : "classifies"
```

---

## 3. Table Catalog (25 Tables)

### Application & Settings
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `roles` | Application roles (`admin`, `manager`, `cashier`, `inventory_clerk`) | `uq_roles_name`, `uq_roles_slug` |
| `users` | Local application user accounts | `uq_users_username`, `uq_users_email`, FK `role_id` (`ON DELETE RESTRICT`) |
| `company_settings` | Business profile, GSTIN, PAN, state code, address, logo path | FK `updated_by` -> `users.id` (`ON DELETE SET NULL`) |
| `invoice_settings` | Document prefixes, next sequence numbers, padding, bank/UPI details | Supports `INV-`, `PUR-`, `SRN-`, `PRN-` counters |
| `audit_logs` | Immutable action trail (`old_values`/`new_values` JSON) | Indexed by `user_id`, `(entity_type, entity_id)`, `created_at` |

### Product & Inventory
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `categories` | Product categories | `uq_categories_name` |
| `units` | Units of measurement (`pcs`, `kg`, `ltr`, etc.) | `uq_units_name`, `uq_units_short_name`, `allow_decimal` flag |
| `products` | Master product catalog | `uq_products_sku`, `uq_products_barcode`, `DECIMAL(12,2)` prices, `DECIMAL(12,3)` stock, `gst_rate` `DECIMAL(5,2)`, `tax_type` enum |
| `stock_adjustments` | Manual stock adjustment headers (`damage`, `loss`, `expired`, `audit_correction`, `opening_stock`) | `uq_stock_adjustments_number` |
| `stock_adjustment_items` | Line items for each stock adjustment | `ON DELETE CASCADE` on header, `ON DELETE RESTRICT` on `product_id` |
| `stock_movements` | Append-only stock ledger recording every stock delta and `balance_after` | Indexed by `(product_id, created_at)` and `(reference_type, reference_id)` |

### Customers & Suppliers
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `customers` | Customer profiles, GSTIN, state code, billing/shipping address, balances | Indexed by `name`, `phone`, `gstin` |
| `suppliers` | Supplier profiles, contact person, GSTIN, state code, balances | Indexed by `name`, `phone`, `gstin` |

### Purchases & Supplier Payments
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `purchases` | Purchase bills from suppliers with GST breakdown & payment status | `uq_purchases_number`, FK `supplier_id` (`ON DELETE RESTRICT`) |
| `purchase_items` | Line-item snapshots (`product_name`, `sku`, `hsn_code`, `unit_short_name`, tax rates & amounts) | `ON DELETE CASCADE` on `purchase_id`, `ON DELETE RESTRICT` on `product_id` |
| `purchase_returns` | Purchase return headers linked to `purchases` and `suppliers` | `uq_purchase_returns_number`, `ON DELETE RESTRICT` |
| `purchase_return_items` | Line items reversing specific `purchase_items` | `ON DELETE RESTRICT` on `purchase_item_id` and `product_id` |
| `supplier_payments` | Payments made to suppliers (bill-linked or on-account) | `uq_supplier_payments_number`, `status` (`completed`/`reversed`) |

> **Design Note (`supplier_payments`)**: Separated from customer `payments` so supplier payables and customer receivables maintain clean foreign keys (`supplier_id`/`purchase_id` vs `customer_id`/`invoice_id`) without polymorphic nullable columns.

### Sales, Billing & Customer Payments
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `invoices` | Sales invoices with customer snapshot, GST totals, discount, round-off, payment status, cancellation metadata | `uq_invoices_number`, FK `customer_id` (`ON DELETE RESTRICT`) |
| `invoice_items` | Historical product/price/tax snapshots at the time of billing | `ON DELETE CASCADE` on `invoice_id`, `ON DELETE RESTRICT` on `product_id` |
| `payments` | Customer payments against invoices | `uq_payments_number`, `status` (`completed`/`reversed`) |
| `sales_returns` | Sales return / credit note headers linked to `invoices` | `uq_sales_returns_number`, `ON DELETE RESTRICT` |
| `sales_return_items` | Line items reversing specific `invoice_items` | `ON DELETE RESTRICT` on `invoice_item_id` and `product_id` |

### Expenses
| Table | Purpose | Key Constraints & Notes |
|---|---|---|
| `expense_categories` | Expense classification (`Rent`, `Utilities & Electricity`, etc.) | `uq_expense_categories_name` |
| `expenses` | Operational expense records (`amount`, `gst_amount`, `total_amount`, payment method) | `uq_expenses_number`, FK `expense_category_id` (`ON DELETE RESTRICT`) |

---

## 4. Financial, GST & Stock-Management Assumptions

1. **Precision**:
   - All monetary columns use `DECIMAL(12,2)` (with `round_off` as `DECIMAL(6,2)`).
   - All quantities and stock levels use `DECIMAL(12,3)` to support fractional units (`kg`, `ltr`, `mtr`, `g`, `ml`).
   - All tax and discount percentages use `DECIMAL(5,2)`.
   - `FLOAT` and `DOUBLE` are never used.
2. **GST Supply Type & Tax Split**:
   - `supply_type` (`intra_state` vs `inter_state`) is determined by comparing `company_settings.state_code` with the party's `state_code` (defaulting to `intra_state` for local walk-in sales).
   - **Intra-state**: `cgst_rate = gst_rate / 2`, `sgst_rate = gst_rate / 2`, `igst_rate = 0.00`.
   - **Inter-state**: `igst_rate = gst_rate`, `cgst_rate = 0.00`, `sgst_rate = 0.00`.
   - **Non-taxable / Zero-rated**: `tax_type` (`taxable`, `exempt`, `zero_rated`, `non_gst`) allows zero-tax items with `gst_rate = 0.00`.
   - **Tax-inclusive vs Tax-exclusive**: Supported at both product default (`products.is_tax_inclusive`) and transaction/line-item level (`is_tax_inclusive`). For inclusive pricing, `taxable_amount = line_net / (1 + gst_rate / 100)`.
   - **Rounding**: Line-level tax amounts are rounded to 2 decimal places (`HALF_UP`), and any invoice-level rounding adjustment is recorded explicitly in `round_off`.
3. **Historical Snapshots & Immutability**:
   - `invoice_items` and `purchase_items` store `product_name`, `sku`, `hsn_code`, `unit_short_name`, unit price/cost, and tax breakdown so later edits to `products` never alter past invoices.
   - Financial transactions are never hard-deleted (`ON DELETE RESTRICT` on all financial FKs); cancellations and returns use `status` transitions and reversal records.
4. **Stock Ledger**:
   - `stock_movements` is the traceable audit ledger for every inventory change, storing `quantity_change` (signed), `balance_after`, `movement_type`, and `(reference_type, reference_id)`.
   - All stock + financial updates in Phase 4+ must execute inside database transactions (`PDO::beginTransaction()` / `commit()` / `rollBack()`).

---

## 5. Database Setup, Migration & Seeder Commands

Run all commands from `backend/` (or using `composer --working-dir=backend`):

```powershell
# Check migration status
composer --working-dir=backend run migrate:status

# Run all pending migrations
composer --working-dir=backend run migrate

# Run all idempotent reference seeders
composer --working-dir=backend run seed

# Rollback the last migration (use only on test/non-production data)
composer --working-dir=backend run migrate:rollback
```

### Initial Admin Account Provisioning (Optional)
`AdminUserSeeder` never hardcodes a default password. To create an initial admin user during seeding, set `ADMIN_SETUP_PASSWORD` (and optionally `ADMIN_SETUP_USERNAME`, `ADMIN_SETUP_NAME`, `ADMIN_SETUP_EMAIL`) in `backend/.env` or the shell environment before running `seed`. If `ADMIN_SETUP_PASSWORD` is unset, `AdminUserSeeder` safely skips.

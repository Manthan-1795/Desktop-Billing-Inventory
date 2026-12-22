# Phase 18 — Variant-Level Low Stock Notifications Report

## 1. Database & Schema Review
- Inspected existing `product_variants` table: it already includes `min_stock_level INT UNSIGNED NOT NULL DEFAULT 0` and `current_stock INT NOT NULL DEFAULT 0` (standardized to integers in Phase 16) with foreign keys to `products.id`.
- **No destructive or duplicate migrations were needed** — all existing product and variant stock values, thresholds, and movement ledgers are preserved.

---

## 2. Variant-Level Detection & Notification Logic

### Classification Rules (`InventoryRepository` & `InventoryService`)
Evaluated on active variants of active products (`p.is_active = 1 AND pv.is_active = 1`):
- **Out of Stock**: `pv.current_stock <= 0`
- **Low Stock**: `pv.current_stock > 0 AND pv.min_stock_level > 0 AND pv.current_stock <= pv.min_stock_level`
- **In Stock**: `pv.current_stock > 0 AND (pv.min_stock_level = 0 OR pv.current_stock > pv.min_stock_level)`

### Grouped Notifications & Real-Time Updates
- `InventoryService::getSummary()` groups affected variants by `product_id` into `alerts` (`product_id`, `name`, `sku`, `unit_short_name`, `affected_count`, `stock_status`, and `variants: [{ variant_id, size, colour, colour_hex, current_stock, min_stock_level, stock_status }]`).
- `InventoryRepository::getSummaryMetrics()` computes variant-level `low_stock_count`, `out_of_stock_count`, and `total_stock_value`.
- `DashboardService::getDashboardData()` reuses `InventoryService::getSummary()` so Dashboard counts (`low_stock_variant_count`, `out_of_stock_variant_count`) and `low_stock_products` match Inventory and the Notification Bell.
- **Automatic Synchronization**: Because alerts are derived directly from `product_variants` inside the transactional stock ledger, any finalized sale, received purchase, sales/purchase return, manual stock adjustment, product/variant deactivation, or threshold change immediately updates or clears notifications without duplicate or stale entries.
- **Minimum Stock Endpoint**: Added `PATCH /api/v1/inventory/variants/{id}/min-stock` (`InventoryController::updateVariantMinStock`) with integer validation (`min_value:0`, `max_value:1000000`).

---

## 3. UI Changes
- **Notification Bell** ([Header.jsx](file:///d:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/components/Header.jsx)):
  - Displays total affected variant count badge on the Bell icon.
  - Opens a grouped popover listing each product (`Anarkali — 3 variants`), its affected Size & Colour variants with colour swatch, `current / min`, and `Low` / `Out` badge.
  - Listens for `'inventory-updated'` events dispatched by Billing, Purchases, Returns, and Inventory actions for immediate refresh.
- **Dashboard** ([DashboardPage.jsx](file:///d:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/DashboardPage.jsx)):
  - **Low-Stock Alerts** card displays low/out-of-stock variant counts and grouped product → variant rows.
- **Inventory Screen** ([InventoryPage.jsx](file:///d:/Mini-Projects/Desktop-Billing-Inventory/frontend/src/pages/InventoryPage.jsx)):
  - Summary cards show **Low-Stock Variants** and **Out-of-Stock Variants**.
  - **Variant Stock Alerts** card shows grouped product → variant alerts with direct per-variant **Adjust** actions.
  - **Variant-Level Stock** table includes a **Min Stock** column with inline edit modal (`updateVariantMinStock`), alongside product search and Size, Colour, and Stock Status filters.

---

## 4. Verification & Test Results
- **Frontend Production Build** (`npm --prefix frontend run build`): **Passed** (`✓ built in 14.98s`).
- **`backend/tests/VariantLowStockNotificationsTest.php`**: **7 passed, 0 failed** (covers sufficient total stock with low variant, multiple low variants grouped without duplicates, per-variant min-stock thresholds & negative rejection, zero-stock Out of Stock status, purchase replenishment clearing alert, sale triggering alert & restocking return clearing it, Dashboard variant counts, and disabled product hiding stale alerts).
- **`backend/tests/ClothingVariantsTest.php`**: **8 passed, 0 failed**.
- **`backend/tests/SmartProductManagementTest.php`**: **9 passed, 0 failed**.
- **`backend/tests/RouteAuthHardeningTest.php`**: **7 passed, 0 failed**.
- **`backend/tests/ValidationAuditTest.php`**: **31 passed, 0 failed**.

---

## 5. Remaining Limitations
- Variants with `min_stock_level = 0` only alert when stock reaches `0` (Out of Stock), by design so `0` can disable low-stock warnings for slow-moving sizes.

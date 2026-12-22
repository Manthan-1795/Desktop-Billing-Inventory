# Products Page — Inventory Financial Summary Report

## 1. Overview
Added an **Inventory Financial Summary** section to the **Products** page, positioned directly below the sticky page header & search/filter controls and immediately above the product table.

---

## 2. Calculation Rules (`ProductRepository::getInventoryFinancialSummary()`)

Derived dynamically from all **active products** (`products.is_active = 1`) and **active variants** (`product_variants.is_active = 1`) with positive current stock (`pv.current_stock > 0`):

- **Total Cost Value**:
  `ROUND(SUM(pv.current_stock * COALESCE(pv.cost_price, p.cost_price)), 2)`
- **Total Selling Value**:
  `ROUND(SUM(pv.current_stock * COALESCE(pv.selling_price, p.selling_price)), 2)`
- **Expected Profit**:
  `Total Selling Value − Total Cost Value`
- **Total Pieces**:
  `SUM(pv.current_stock)`

### Key Guarantees
- Uses current variant-level stock, never opening stock or historical sales quantities.
- Respects variant-specific `cost_price` and `selling_price` overrides while falling back to product-level prices via `COALESCE`.
- Excludes disabled products and inactive variants.
- Returned directly inside `GET /api/v1/products` (`financial_summary`) with zero extra API calls.
- Does not store independent financial records or alter P&L reports, GST calculations, or historical invoices.

---

## 3. UI & Automatic Updates (`ProductsPage.jsx`)
- **Three Compact Summary Cards** in a responsive 3-column grid (`sm:grid-cols-3`):
  1. **Total Cost Value** — displays INR amount (2 decimal places), active piece count (`pcs in active stock`), and tooltip `"Current inventory valued at purchase cost."`
  2. **Total Selling Value** — displays INR amount (2 decimal places) and tooltip `"Potential revenue from selling current inventory."`
  3. **Expected Profit** — subtle positive emerald card styling (`Estimated on current inventory`) and tooltip `"Potential profit if all current inventory is sold."`
- **Automatic Refresh**: Updates automatically on page load, product create/edit/status toggle, and via `'inventory-updated'` events from purchases, billing, returns, and inventory adjustments.

---

## 4. Verification Results
- `backend/tests/ProductInventoryFinancialSummaryTest.php`: **3 passed, 0 failed** (covers common pricing, variant-specific pricing, zero-stock variants, purchase receiving, sales invoice finalization, stock adjustments, and disabled product exclusion).
- `npm --prefix frontend run build`: **Passed**.

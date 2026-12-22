# Inventory — Show All Variant Stock Alerts Report

## 1. Summary

Added a **Show All Alerts** button inside the compact single-card **Variant Stock Alerts** section on the Inventory page, opening an **All Variant Stock Alerts** modal (`size="xl"`) that lists every currently affected `(Product, Colour, Size)` variant without elongating the main Inventory page.

---

## 2. Modified Files

| File | Changes |
|---|---|
| `backend/src/Models/InventoryRepository.php` | Updated `getAlertVariants(?int $limit = null)` so passing `null` returns all active low-stock and out-of-stock variants without a fixed 200-row cap. |
| `backend/src/Services/InventoryService.php` | Updated `getSummary()` to call `getAlertVariants(null)` so `alerts` and `variant_alerts` include every affected variant. |
| `frontend/src/pages/InventoryPage.jsx` | Added `Show All Alerts (<count>)` button in the `Variant Stock Alerts` card header and the `All Variant Stock Alerts` modal with product grouping, colour-wise alphabetical sorting, ascending numeric size sorting, product/colour search, status filters (`All Alerts`, `Low Stock`, `Out of Stock`), `View Product` navigation, `Adjust` stock button, and loading/empty states. |
| `frontend/src/pages/ProductsPage.jsx` | Added `location.state?.viewProductId` support so clicking `View Product` from an alert opens that product's details modal directly. |

---

## 3. Verification Results

1. **Frontend Production Build**
   - `npm --prefix frontend run build`: Passed (`✓ built in 13.36s`).

2. **Backend Regression Tests**
   - `php backend/tests/VariantLowStockNotificationsTest.php`: **8 passed, 0 failed**.

3. **Electron Desktop Verification (`BrowserWindow` via CDP)**
   - **All Alerts Display**: Clicking `Show All Alerts (126)` opened the `All Variant Stock Alerts` modal showing **126** affected variants (`74` Low Stock + `52` Out of Stock), with `View Product` and `Adjust` actions.
   - **Filtering & Empty State**:
     - `Low Stock` filter: `74` affected variants.
     - `Out of Stock` filter: `52` affected variants.
     - Unmatched search (`zzznotfound`): Displayed `"No matching alerts found"`.
   - **Responsive Window Sizes**:
     - `960 × 640`: `scrollWidth === 960` (no horizontal overflow)
     - `1200 × 800`: `scrollWidth === 1200` (no horizontal overflow)
     - `1440 × 900`: `scrollWidth === 1440` (no horizontal overflow)
   - **Themes**: Light and dark themes verified (`darkActive: true`).

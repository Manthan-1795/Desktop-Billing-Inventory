# Reports & Analytics Methodology (Phase 12)

## 1. General Financial Rules
- **Lifecycle Filtering**: Only `finalized` invoices, `received` purchases, `completed` returns/payments, and `recorded` expenses are included. `draft`, `cancelled`, and `reversed` records are excluded.
- **Inclusive Date Boundaries**: All date filters use `>= date_from AND <= date_to` so transactions on the final selected day are always included.
- **Decimal Precision**: Monetary aggregations use integer-paise arithmetic in `ReportService`.

---

## 2. Report Definitions & Formulas

### A. Sales Report (`GET /api/v1/reports/sales`)
- **Gross Sales**: `SUM(invoices.total_amount)` for finalized invoices.
- **Sales Returns**: `SUM(sales_returns.total_amount)` for completed returns in the period.
- **Net Sales**: `Gross Sales - Sales Returns`.
- **Average Invoice Value**: `Gross Sales / Invoice Count`.
- **Grouping**: `day` (`%Y-%m-%d`), `week` (`%x-W%v`), `month` (`%Y-%m`).

### B. Purchase Report (`GET /api/v1/reports/purchases`)
- **Gross Purchases**: `SUM(purchases.total_amount)` for received purchases.
- **Purchase Returns**: `SUM(purchase_returns.total_amount)` for completed returns.
- **Net Purchases**: `Gross Purchases - Purchase Returns`.

### C. Inventory Report (`GET /api/v1/reports/inventory`)
- **Current Stock Valuation**: `SUM(products.current_stock * products.cost_price)` across active products.
- **Movement Summary**: Aggregated from `stock_movements` grouped by `movement_type`.
- **Limitation**: `products.cost_price` reflects the *current* unit cost; historical FIFO/LIFO cost layers are not stored in the current schema.

### D. Profit & Loss Report (`GET /api/v1/reports/profit-loss`)
- **Actual Figures**:
  - `sales_revenue_ex_gst`: `SUM(invoices.taxable_amount)`
  - `sales_returns_ex_gst`: `SUM(sales_returns.subtotal)`
  - `net_sales_revenue`: `sales_revenue_ex_gst - sales_returns_ex_gst`
  - `operating_expenses`: `SUM(expenses.amount)` (excluding GST)
- **Estimated Figures (`is_estimated: true`)**:
  - `estimated_cogs`: `SUM(invoice_items.quantity * products.cost_price) - SUM(sales_return_items.quantity * products.cost_price)`
  - `estimated_gross_profit`: `net_sales_revenue - estimated_cogs`
  - `estimated_net_profit`: `estimated_gross_profit - operating_expenses`
- **Limitation**: `invoice_items` does not snapshot `cost_price` at the time of sale; COGS and profit figures are explicitly marked as estimates based on current `products.cost_price`.

### E. GST Report (`GET /api/v1/reports/gst`)
- Summarizes `invoice_items` by `tax_type` (`taxable`, `exempt`, `zero_rated`, `non_gst`).
- **Net Output GST**: Finalized sales `(CGST, SGST, IGST)` minus completed `sales_returns` `(CGST, SGST, IGST)`.
- **Net Input GST**: Received purchases `(CGST, SGST, IGST)` minus completed `purchase_returns` `(CGST, SGST, IGST)`.

### F & G. Customer & Supplier Outstanding Reports
- Reconciled with Dashboard, Customers, and Suppliers:
  - `outstanding_amount = GREATEST(total_amount - completed_payments - completed_returns, 0)`.

### H. Expense Report (`GET /api/v1/reports/expenses`)
- Summarizes `recorded` expenses by `expense_categories`, `payment_method`, and daily/monthly trend, including `amount`, `gst_amount`, and `total_amount`.

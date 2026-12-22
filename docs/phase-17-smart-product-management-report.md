# Phase 17 — Smart Product Pricing, Document Management & Product Automation Report

## 1. Features Implemented

### A. Smart Product Pricing
- **Markup-on-Cost Formula** (authoritative decimal-safe paise calculation in `ProductService::calculateSellingPrice()` and live preview in `ProductsPage.jsx`):
  - `Selling Price = Purchase Price + (Purchase Price × Profit Percentage / 100)`, rounded to 2 decimal places.
  - Example: `₹700.00` purchase price + `7.00%` profit = `₹749.00`.
- **Default & Per-Product Markup**:
  - Default profit percentage is `7.00%` on new products and customizable per product (`0.00%` to `1000.00%`).
  - Automatic recalculation updates `selling_price` whenever `cost_price` or `profit_percent` changes.
- **Manual Selling Price Override**:
  - Editing the Selling Price directly marks `is_selling_price_overridden = true` and displays a **Manual Override** badge.
  - Subsequent purchase price changes do not overwrite a manually overridden selling price.
  - An explicit **Use Auto Price** button restores automatic markup calculation.
- **Variant Pricing & Bulk Apply**:
  - When `Vary price by Size & Colour` is enabled, individual variants support per-variant `cost_price`, `profit_percent`, `selling_price`, and `is_selling_price_overridden`.
  - A **Common Cost (₹)** / **Common Markup (%)** → **Apply to All Variants** toolbar populates all selected size/colour variants in one click.
- **Product Price History**:
  - Every product creation, product price edit, and variant price edit records previous and new `cost_price`, `profit_percent`, `selling_price`, override flag, change source, timestamp, and actor in `product_price_history`.
  - Displayed in the **Product Details** modal without fabricating historical entries for pre-existing products.

### B. Product Document Management
- **Multi-Document Attachments** (`ProductDocumentsPanel.jsx` + `ProductController` / `ProductService`):
  - Supports **PDF**, **JPG/JPEG**, **PNG**, **DOC**, and **DOCX** up to **10 MB** per file.
  - Drag-and-drop upload, Browse Files (multi-select), category tagging (`Product Catalogue`, `Fabric Details`, `Supplier Invoice`, `Design Reference`, `Other`), inline label/category editing, file replacement, authenticated inline preview (PDF & images), download, and delete with confirmation.
  - New products can queue documents before saving and upload them automatically upon creation.
- **Local AppData Storage & Security**:
  - Files are stored outside the install directory in `%APPDATA%\DesktopBillingInventory\assets\documents` with randomized safe filenames (`doc_<productId>_<timestamp>_<rand>.<ext>`).
  - Backend validates file size, extension, and actual MIME content (`finfo`, plus `word/document.xml` verification for `.docx`).
  - Path traversal is prevented via `basename()` + `realpath()` prefix checks.
  - All document endpoints require an authenticated session and `X-DBI-Client`.
- **Backup & Restore Integration**:
  - `BackupService` includes `assets/documents/*` alongside `assets/products/*` in `.assets.zip` companion archives and restores missing document files automatically during backup restore.

### C. Product Automation & Form Organization
- **Automatic SKU**: `GET /api/v1/products/next-sku` generates the next unique `CL-###` SKU on product creation (with an **Auto** button), while remaining editable and checking uniqueness before saving.
- **Duplicate Product**: `POST /api/v1/products/{id}/duplicate` and the Duplicate modal allow copying product details, pricing configuration, and optionally variant setup (defaulting opening stock to `0` unless explicitly selected), without copying transaction/document/price history.
- **Low-Stock Variant Indicators**: Products listing highlights low/out-of-stock variants (`Low/Out: 32 Black, 36 Pink`) and Product Details displays a per-variant `Status` badge (`OK` / `Low` / `Out`).
- **6-Section Product Form**: Organized into Basic Information, Product Image (Optional), Size & Colour Variants, Pricing, Profit & Tax, Product Documents (Optional), and Description & Status.

---

## 2. Database Changes & Migrations

Migration executed: `database/migrations/20261222001200_add_smart_pricing_docs_and_history.php` (`phinx migrate` completed in `0.7480s`).

- **`products`**: Added `profit_percent DECIMAL(6,2) NOT NULL DEFAULT 7.00` and `is_selling_price_overridden TINYINT(1) NOT NULL DEFAULT 0` (existing products whose selling price differed from 7% markup were marked `is_selling_price_overridden = 1` to preserve existing prices).
- **`product_variants`**: Added `profit_percent DECIMAL(6,2) NULL` and `is_selling_price_overridden TINYINT(1) NOT NULL DEFAULT 0`.
- **`product_documents`**: Added table storing `product_id` (FK cascade), `display_name`, `original_filename`, `stored_filename`, `category`, `mime_type`, `file_size`, `created_at`, `updated_at`.
- **`product_price_history`**: Added table storing `product_id` (FK cascade), `variant_id` (nullable FK cascade), previous/new cost, markup %, selling price, override flags, `change_source`, `changed_by`, `created_at`.

---

## 3. API Changes

Added authenticated endpoints under `/api/v1/products` in `backend/src/Routes/api.php`:
- `GET /api/v1/products/next-sku`
- `POST /api/v1/products/{id}/duplicate`
- `GET /api/v1/products/{id}/documents`
- `POST /api/v1/products/{id}/documents`
- `PATCH /api/v1/products/{id}/documents/{docId}`
- `POST /api/v1/products/{id}/documents/{docId}/replace`
- `GET /api/v1/products/{id}/documents/{docId}/download` (`?inline=1` for preview)
- `DELETE /api/v1/products/{id}/documents/{docId}`

---

## 4. Verification & Test Results

- **Frontend Production Build** (`npm --prefix frontend run build`): **Passed** (`✓ built in 6.19s`).
- **`backend/tests/SmartProductManagementTest.php`**: **9 passed, 0 failed** (covers ₹700 @ 7% = ₹749, 10% = ₹770, cost change recalculation, manual override preservation, auto-price restore, variant markup & price history, auto SKU & duplicate product, document upload/MIME rejection/rename/replace/download/backup+restore/delete, and 401 unauthorized protection).
- **`backend/tests/ClothingVariantsTest.php`**: **8 passed, 0 failed**.
- **`backend/tests/ProductImageTest.php`**: **12 passed, 0 failed**.
- **`backend/tests/RouteAuthHardeningTest.php`**: **7 passed, 0 failed**.
- **`backend/tests/ValidationAuditTest.php`**: **31 passed, 0 failed**.

---

## 5. Limitations / Notes
- Historical sales invoices, purchases, and returns continue to use their immutable line-item price snapshots and are unaffected by product price updates.
- Purchase receiving preserves existing product costing and does not overwrite manually overridden selling prices; owners can recalculate from the product edit form at any time.

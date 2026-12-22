# Settings & Local Authentication Guide (Phase 13)

## 1. First-Run Administrator Setup
- On a fresh database with zero rows in `users`, `GET /api/v1/auth/status` returns `needs_setup: true`.
- The Settings page (or `POST /api/v1/auth/setup`) prompts to create the initial `admin` user.
- Passwords are hashed with PHP `password_hash(..., PASSWORD_DEFAULT)` and are never hardcoded or returned in API responses.
- Once one user exists, `/api/v1/auth/setup` is permanently locked (`409 Conflict`).

## 2. Session & Role-Based Access Control
- Sessions are stored locally as random 64-character hex tokens in `%APPDATA%\DesktopBillingInventory\sessions` with a 12-hour TTL.
- Protected endpoints (`/api/v1/settings/*` and `/api/v1/backup*`) require `Authorization: Bearer <token>` from an `admin` user (`401` if missing/expired, `403` if non-admin).

## 3. Settings Modules
- **Company Profile (`company_settings`)**: Business name, legal name, GSTIN (15-char validated), PAN, state & 2-digit state code, contact details, address, and local logo upload (PNG/JPEG/WebP, max 2 MB).
- **Invoice Settings (`invoice_settings`)**: Document prefixes (`INV-`, `PUR-`, `SRN-`, `PRN-`), zero-padding, default tax-inclusive toggle, payment terms, terms & conditions, footer note, and bank/UPI details. Updating prefixes never resets `next_*_number` counters.
- **Application Preferences**: Currency code/symbol, date format, default page size, and low-stock warning toggle stored in `%APPDATA%\DesktopBillingInventory\config\app_preferences.json`.

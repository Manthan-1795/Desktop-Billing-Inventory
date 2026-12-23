# Installer Source Mismatch Investigation & Resolution Report

**Date:** 23/12/2026  
**Project Directory:** `D:\Mini-Projects\Desktop-Billing-Inventory`  
**Previous Version:** `0.1.0`  
**New Release Version:** `0.2.0`

---

## 1. Exact Root Cause

1. **Stale Running Installation & Single-Instance Lock:**  
   At the time of investigation, an older `0.1.0` installation of the application (`LastWriteTime: 23/12/2026 10:11 AM`) was running from `D:\DeskTop Billing Application\desktop-billing-inventory\Desktop Billing & Inventory.exe` (PIDs `17872`, `19028`, `23108`, `24412`), locking its `resources\app.asar` (`EPERM`).
   - Because `electron/main.js` enforces `app.requestSingleInstanceLock()`, launching any newly installed `Desktop Billing & Inventory.exe` immediately exited (`app.exit(0)`) and focused the already-running `10:11 AM` window.
   - Additionally, `package.json` had `"allowToChangeInstallationDirectory": true` and `"version": "0.1.0"` for both the `10:11 AM` build and the `3:26 PM` build, so running the `0.1.0` installer without closing the old directory or installing to a different folder left the `10:11 AM` build active.
2. **Which Frontend Build Was Originally Packaged:**  
   - `D:\Mini-Projects\Desktop-Billing-Inventory\dist\win-unpacked\resources\app.asar` (`3:26 PM`) **did** contain the fresh `frontend/dist` (`SettingsPage-lBBr9tJH.js`, SHA-256 `A1E27A35B0C3976DC25631B2ED82BB6F6588A10D57D3D8347B1B25BBFC211B9C`; `ProductsPage-TqJALWm3.js`, SHA-256 `307E882B48F276392972842EE90C170709F1BA76FFE294A3BDC9462F467`), matching `frontend/dist` byte-for-byte.
   - `frontend/dist` was **not** stale in the workspace; the mismatch occurred because Windows was running the locked `10:11 AM` installation in `D:\DeskTop Billing Application\desktop-billing-inventory\`.
3. **Production Loader Verification:**  
   - `electron/main.js` loads `path.join(__dirname, '..', 'frontend', 'dist', 'index.html')` via `mainWindow.loadFile(...)` when `app.isPackaged` is `true`, and `frontend/vite.config.js` uses `base: './'` and `emptyOutDir: true`. No development Vite server URL is loaded in packaged mode.

---

## 2. Changes Made to Build & Packaging Scripts

1. **Added [clean-build.mjs](file:///d:/Mini-Projects/Desktop-Billing-Inventory/scripts/clean-build.mjs):**  
   Removes generated `frontend/dist`, `dist`, and `build-resources` before each release build so stale artifacts cannot be packaged. User data in `%APPDATA%\DesktopBillingInventory` and source files are untouched.
2. **Added [verify-dist.mjs](file:///d:/Mini-Projects/Desktop-Billing-Inventory/scripts/verify-dist.mjs):**  
   Runs immediately after `npm run build` and before `npm run pack:prepare` / `electron-builder`, verifying `frontend/dist/index.html`, JS bundles, and required latest feature markers (`Barcode Label Footer Text`, `Document & Barcode Customization`, `invoice_header_name`, `Walk-in Customer`). Aborts packaging if any check fails.
3. **Updated [package.json](file:///d:/Mini-Projects/Desktop-Billing-Inventory/package.json):**  
   - Incremented version from `0.1.0` to **`0.2.0`**.
   - Updated `dist:win` to:  
     `npm run build:clean && npm run build && npm run build:verify && npm run pack:prepare && electron-builder --win nsis --x64`

---

## 3. New Release & Installation Verification Results

- **New Application Version:** `0.2.0`
- **New Installer Filename:** `Desktop Billing & Inventory Setup 0.2.0.exe`
- **New Installer Location:** `D:\Mini-Projects\Desktop-Billing-Inventory\dist\Desktop Billing & Inventory Setup 0.2.0.exe`
- **Installer File Size:** `167,071,542` bytes
- **Installer SHA-256 Checksum:** `9DC78FBD0419453A25A82AEAA22B3A6115B6F2C22B514A0A67BF348D7A8A6A08`
- **`app.asar` Parity Verification (Built vs `frontend/dist`):**
  - `frontend/dist/index.html`: **Match (`True`)**
  - `frontend/dist/assets/SettingsPage-lBBr9tJH.js`: **Match (`True`)**
  - `frontend/dist/assets/ProductsPage-TqJALWm3.js`: **Match (`True`)**
- **Installed `app.asar` Verification (`D:\DeskTop Billing Application\desktop-billing-inventory\resources\app.asar`):**
  - Closed the stale `10:11 AM` process and upgraded `D:\DeskTop Billing Application\desktop-billing-inventory` with `Desktop Billing & Inventory Setup 0.2.0.exe /S /D=D:\DeskTop Billing Application\desktop-billing-inventory`.
  - Installed `app.asar` SHA-256 matches the freshly built `v0.2.0` `app.asar` byte-for-byte: `B66F25965C79CB858F5882B1A64DBF4A794A5D2AB5995953D9F1BE17CAA69613` (`True`).
  - Existing AppData business data (`%APPDATA%\DesktopBillingInventory\mysql-data`) confirmed intact (`True`).

### Limitation
- Interactive GUI launch and DOM/UI inspection inside the installed `v0.2.0` Electron window could not be verified from this headless session (`chrome_devtools` MCP unavailable with `DevToolsActivePort` `ENOENT`, and GUI process did not persist when spawned from the tool shell). Bundle parity, production loader paths, installed `app.asar` SHA-256 parity, and AppData preservation were verified directly.

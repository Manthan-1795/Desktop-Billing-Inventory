# Production Build & Windows Installer Guide (Phase 14)

## 1. Architecture Overview

The packaged Windows application bundles all required runtimes so end users do not need Node.js, npm, PHP, Composer, or MySQL installed:

- **Electron (`45.8.2`)**: Single-instance desktop shell (`contextIsolation: true`, `nodeIntegration: false`, `sandbox: true`, `webSecurity: true`), splash screen (`electron/splash.html`), and IPC `invoice:print` handler.
- **React/Vite Production Build**: Loaded from `frontend/dist/index.html` via `file://` in packaged mode.
- **PHP (`8.4.28`)**: Bundled in `resources/runtime/php` with `php.ini` and required extensions (`curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `zip`), plus production-only Composer `vendor/` in `resources/backend`.
- **MySQL (`8.4.5` LTS)**: Bundled `mysqld.exe`, `mysqladmin.exe`, runtime DLLs, and `share/` in `resources/runtime/mysql`.

## 2. Startup & Shutdown Sequence

1. Electron acquires a single-instance lock (`app.requestSingleInstanceLock()`).
2. Splash screen opens while `ProductionRuntimeManager` (`electron/runtimeManager.js`) initializes:
   - Creates `%APPDATA%\DesktopBillingInventory\{mysql-data,config,logs,invoices,backups,assets,sessions}`.
   - On first launch (`mysql-data/mysql` missing), runs `mysqld.exe --initialize-insecure`.
   - Starts `mysqld.exe` on `127.0.0.1:<free-port>`.
   - Provisions `inventory_billing_db` and least-privilege `billing_app@127.0.0.1` user with a random password saved to `%APPDATA%\DesktopBillingInventory\config\db.env` (never overwriting existing data).
   - Runs Phinx migrations (`database/migrations`) and `ReferenceDataSeeder` (`database/seeds`).
   - Starts `php.exe -S 127.0.0.1:<free-port> -t public` with `APP_ENV=production` and `DBI_*` data paths.
   - Polls `http://127.0.0.1:<phpPort>/api/v1/health` before opening the main window.
3. On exit (`before-quit`), Electron shuts down PHP (`SIGTERM`) and MySQL (`mysqladmin shutdown`) cleanly.

## 3. Data & Upgrade Isolation

- **Install directory**: Read-only binaries/resources (`Program Files\Desktop Billing & Inventory`).
- **User data directory**: `%APPDATA%\DesktopBillingInventory` (preserved across upgrades and uninstalls with `deleteAppDataOnUninstall: false`).

## 4. Building the Windows Installer

```powershell
npm run build
npm run pack:prepare
npx electron-builder --win nsis --x64
```

Output installer and unpacked app are written to `dist/`.

## 5. Licensing Notes

See `THIRD_PARTY_LICENSES.txt` for MIT, PHP 3.01, LGPL-2.1, and MySQL 8.4 Community Edition GPLv2 notices.

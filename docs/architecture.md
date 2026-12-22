# Architecture Notes (Phase 2)

- **Offline-First**: No cloud database, no cloud auth, no external runtime API dependencies.
- **Local Services**:
  - Frontend dev server: `http://127.0.0.1:5173`
  - PHP REST API: `http://127.0.0.1:8080`
  - MySQL 8.4 Server: `127.0.0.1:3306`
- **Production Data Boundary**: User data (logs, generated PDFs, backups, config) will reside outside the installation directory (e.g., `%APPDATA%` / Electron `userData`), to be finalized during production packaging.

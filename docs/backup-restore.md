# Offline Database Backup & Restore Guide (Phase 13)

## 1. Backup Engine & Storage Location
- Backups are generated using a **pure PHP PDO SQL dump engine** (`BackupService`), eliminating any dependency on `mysqldump.exe` paths across Windows installations.
- Backups are stored outside the application installation directory in:
  `%APPDATA%\DesktopBillingInventory\backups`
- Each backup includes a structured header (`-- DesktopBillingInventory Backup`, `-- Version: 1.0`, `-- Database`, `-- Created`, `-- Checksum: <sha256>`, and `-- HMAC: <hmac-sha256>`).
- **Integrity Boundary**: The SHA-256 checksum detects accidental file corruption, and the HMAC-SHA256 signature (keyed by `%APPDATA%\DesktopBillingInventory\config\backup.key`) raises the bar against backup-only tampering. Because this is a single-PC offline desktop app, an attacker with full local `%APPDATA%` filesystem access could access both the backup and the key file.

## 2. Safe Restore Workflow
1. **Filename & Path Validation**: Rejects any identifier containing `..` or characters outside `[A-Za-z0-9_\-\.]+\.sql`, and verifies `realpath` containment.
2. **Checksum, HMAC & Completeness Validation**: Verifies SHA-256 checksum, HMAC-SHA256, and the `SET FOREIGN_KEY_CHECKS = 1;` completion marker (rejecting truncated backups).
3. **Strict Statement Allowlist**: Strips/rejects unquoted SQL comments (including `/*!...*/` conditional comments), rejects qualified `db.table` references, and allows ONLY `SET FOREIGN_KEY_CHECKS = 0|1`, `DROP TABLE IF EXISTS \`table\``, `CREATE TABLE \`table\` (...)`, and `INSERT INTO \`table\` (...) VALUES ...`.
4. **Concurrency Lock**: Acquires an exclusive file lock (`restore.lock`) so concurrent backups/restores are blocked (`409`).
5. **Automatic Pre-Restore Backup**: Automatically creates `pre_restore_YYYYMMDD_His_XXXX.sql` before modifying the database.
6. **Post-Restore Verification & Recovery**: Verifies table presence (`SHOW TABLES` & `roles`) after execution; if any statement fails, automatically attempts recovery from the pre-restore backup. If both restore and automatic recovery fail, an HTTP `500` error is returned naming the `pre_restore_*.sql` file for manual recovery.

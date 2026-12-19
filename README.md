# Hardware Store POS & Commercial SaaS Platform

A production-hardened Point of Sale, Inventory, Purchasing, Accounting, and Multi-Tenant SaaS web application tailored for hardware stores, building-supply yards, and trade counters. Built on **PHP 8+**, **MySQL 8**, **Vanilla JS / Fetch API**, **Chart.js**, and an offline-capable **PWA Service Worker**.

---

## Core Capabilities

- **Core POS & Inventory:** Barcode scanning (keyboard-wedge & camera), measurement units & pack conversions (`pcs`, `box`, `m`, `kg`, `roll`), product variants (size/color/grade), bulk pricing tiers, wholesale & contractor billing, held bills, returns/refunds, thermal 80mm & A4 receipt printing, and full inventory transaction ledger.
- **Cashier Shifts & Controls:** Shift open/close with opening float and physical drawer cash reconciliation, role-based discount caps, and **Manager PIN authorization** for voids, refunds, and discount overrides.
- **Business Management:** Customer credit limits & aging with 1-click **WhatsApp payment reminders** & **WhatsApp receipts**, supplier payables, purchase orders & GRN receiving, **supplier price comparison & auto-reorder suggestions**, operating expenses & cashbook, daily cash closing (Z-Report), quotations, Tax/VAT handling with **CSV/PDF exportable tax ledger**, Profit & Loss, **Dead Stock (30d)** KPI, and **Gross Margin by Category**.
- **Enterprise & Multi-Tenant SaaS:** Strict per-tenant data isolation (`TenantScope`), multi-branch & multi-warehouse stock transfers, subscription plans & billing, automated AES-256-CBC encrypted backups, offline POS queue with atomic UUID sync, owner mobile dashboard, and immutable **Security & Audit Logs**.

---

## Quick Start (Local XAMPP / LAMP)

1. **Configure Environment:**
   Copy `.env.example` to `.env` (or edit `.env`) and configure database credentials, `APP_URL` / `BASE_URL`, `BACKUP_KEY`, and `ALLOW_NEGATIVE_STOCK`:
   ```env
   APP_NAME="Hardware Store POS"
   APP_URL=http://localhost/hardware-store-pos
   BASE_URL=/hardware-store-pos
   DB_HOST=localhost
   DB_NAME=hardware_store_pos
   DB_USER=root
   DB_PASS=
   ALLOW_NEGATIVE_STOCK=0
   DEFAULT_TAX_RATE=0.00
   BACKUP_KEY=change-this-to-a-strong-32-char-secret
   ```
   > **Domain Root Deployments:** Leave `BASE_URL=` empty (or set `APP_URL=https://pos.example.com`) and all URLs automatically resolve from the domain root without changing code.

2. **Run Versioned Database Migrations:**
   ```bash
   php database/migrate.php
   ```
   - Fresh installs generate a **random 14-character admin password**, write it once to `storage/initial_admin_credentials.txt` (gitignored), and set `must_change_password = 1` so the admin must pick a permanent password on first login.
   - Schema changes live in versioned PHP migrations under `database/migrations/` tracked in the `schema_migrations` table.

3. **Set a Manager Override PIN:**
   After signing in, open **Security** in the top navigation (`modules/auth/change_password.php`) or edit any Admin/Manager account (`modules/users/edit.php`) to set a 4–6 digit Manager PIN used to approve voids, refunds, and discounts above cashier role limits.

---

## Security Architecture

| Control | Implementation |
|---|---|
| **Central CSRF Protection** | `App\Core\Security::enforceCsrf()` runs in `app/bootstrap.php` on every `POST`/`PUT`/`PATCH`/`DELETE` request; `assets/js/app.js` attaches `X-CSRF-Token` to all Fetch requests and `_csrf` to all POST forms. |
| **No State-Changing GETs** | All toggles, deletes, status transitions, and tenant/branch switches use CSRF-protected POST forms (`post_action_btn()`). |
| **Authenticated Endpoints** | Every `modules/*` page and `ajax/*.php` endpoint checks `Auth` + granular permissions via `ajax/_auth.php` or `Auth::requirePermission()`. |
| **Session Hardening** | `HttpOnly`, `SameSite=Lax`, auto `Secure` on HTTPS, `session.use_strict_mode=1`, `session.use_only_cookies=1`, and session ID regeneration on login. |
| **Brute-Force Protection** | IP + username login rate limiting (`5` failed attempts → `15 min` lockout tracked in `login_attempts`). |
| **Open-Redirect Guard** | `Security::sanitizeNextUrl()` rejects protocol-relative (`//evil.com`), full-URL schemes, backslashes, and CRLF payloads. |
| **Error Isolation** | Raw `PDOException` / `Throwable` messages are logged to protected `storage/logs/app.log` and never exposed to users. |
| **Server-Authoritative Money & Stock** | `SaleService::createSale()` re-prices every line from DB via `PricingService` using integer-cent math (`App\Core\Money`), locks customer rows (`FOR UPDATE`) for atomic credit checks, locks both `products` and `product_variants` in `InventoryService`, and uses `UNIQUE(client_tx_uuid)` for atomic offline sync deduplication. |
| **Multi-Tenant Isolation** | `App\Core\TenantScope` scopes business records and mutations by `tenant_id`. Verified by `tests/TenantIsolationTest.php`. |
| **Offline Cache Hygiene** | `sw.js` caches **only** static shell assets (CSS, JS, manifest) — never authenticated `.php` pages or `/ajax/` responses — and `modules/auth/logout.php` purges browser `caches` and `sessionStorage` on sign-out. |

---

## Roles & Permissions Matrix

Permissions are customizable per role at **Users → Role Permissions** (`modules/users/roles.php`):

| Role | Default Scope | Max POS Discount (without Manager PIN) |
|---|---|---|
| **Admin** | Full access across all modules, SaaS administration, tax settings, audit logs, and Manager PIN approvals | 100% |
| **Manager** | POS, Products, Inventory, Purchases, Customers, Suppliers, Expenses, Quotations, Deliveries, Reports, Audit Log, Manager PIN approvals | 30% |
| **Cashier** | POS terminal, Shifts, Suspended bills, Customers lookup, Daily summary (voids/refunds & >5% discounts require Manager PIN) | 5% |
| **Inventory Clerk** | Products, Categories, Units, Inventory movements, Warehouses, Purchase Orders & GRN | 0% |

---

## Offline POS & Synchronization Flow

1. When the browser goes offline, the POS status pill switches to **OFFLINE**.
2. Completing a sale queues the order locally in `localStorage` (`assets/js/offline-sync.js`) with a client-generated UUID (`client_tx_uuid`).
3. When connectivity returns (or the user clicks the sync pill), `offline-sync.js` posts queued orders with the CSRF header to `ajax/sync_ajax.php`.
4. `SaleService::createSale()` reserves `client_tx_uuid` under a `UNIQUE` index inside the transaction, re-prices lines authoritatively from the database, deducts stock, and returns `synced` or `duplicate` so retries never double-bill or double-deduct stock.

---

## Automated Encrypted Backups & Restore Procedure

Backups can be triggered in **SaaS → Backups** (`modules/saas/backups.php`) or via cron:
```bash
0 2 * * * /usr/bin/php /var/www/hardware-store-pos/scripts/backup_cron.php >> /var/log/hwpos-backup.log 2>&1
```

Backups are encrypted with **AES-256-CBC** using `SHA-256(BACKUP_KEY)` with a random 16-byte IV prepended to the `.sql.enc` file.

### Restoring an Encrypted Backup
1. Decrypt the backup file using PHP CLI (using the same `BACKUP_KEY` from `.env`):
   ```bash
   php -r '
   $key = hash("sha256", getenv("BACKUP_KEY"), true);
   $raw = file_get_contents("storage/backups/backup_YYYYMMDD_HHMMSS.sql.enc");
   $sql = openssl_decrypt(substr($raw, 16), "AES-256-CBC", $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
   if ($sql === false) { fwrite(STDERR, "Decryption failed\n"); exit(1); }
   file_put_contents("/tmp/restore.sql", $sql);
   '
   ```
2. Import into MySQL and remove the temporary plaintext dump:
   ```bash
   mysql -u root -p hardware_store_pos < /tmp/restore.sql
   rm -f /tmp/restore.sql
   ```

---

## Ubuntu VPS Production Deployment

See [`deploy/ubuntu-vps-setup.md`](deploy/ubuntu-vps-setup.md) and [`deploy/nginx-hardware-pos.conf`](deploy/nginx-hardware-pos.conf) for hardened Nginx + PHP-FPM + Let's Encrypt HTTPS configuration (including blocking direct web access to `/storage/`, `/app/`, `/database/`, and `/.env`).

---

## Automated Tests & CI

Run the full built-in test suite (zero external dependencies required on XAMPP, or via PHPUnit with Composer):
```bash
# Built-in CLI test runner (runs inside rolled-back DB transactions)
php tests/run_tests.php

# Or with Composer + PHPUnit + PHPStan
composer install
composer test
composer analyse
```

GitHub Actions CI (`.github/workflows/ci.yml`) automatically runs `php -l` syntax checks across all PHP files, PHPUnit tests, and PHPStan static analysis on every push and pull request.

---

## License

Released under the [MIT License](LICENSE).

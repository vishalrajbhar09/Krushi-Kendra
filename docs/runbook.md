# Krushi Kendra Retailer ERP — Operations & InfinityFree Runbook

## 1. Local Development & Testing

```bash
# Start MariaDB 11.4 + PHP 8.4 Apache (or equivalent Podman setup)
docker compose up -d
docker compose exec php composer install --working-dir=/var/www/html/backend

# Run backend PHPUnit suite
docker compose exec php backend/vendor/bin/phpunit

# Run frontend unit tests, build production bundle & Playwright E2E
cd frontend
npm install
npm test -- --run
npm run build
npx playwright test
```

## 2. InfinityFree Free Hosting Deployment (FTP)

InfinityFree provides PHP 8.4, MySQL 8.0 / MariaDB 11.4, 5 GB disk, 50,000 hits/day, free SSL, and `.htaccess` — with **no** SSH, Composer, npm, cron, daemons, or non-browser API clients.

1. Build the React SPA locally:
   ```bash
   cd frontend && npm run build
   ```
2. Create a MySQL database and user in the InfinityFree VistaPanel (`MySQL Databases`).
3. Import `backend/schema.sql` via phpMyAdmin (or let `api.php` auto-migrate on first request) and seed your shop + owner user.
4. Create a `.env` file locally (never commit) with your InfinityFree DB credentials and a random 32+ char `APP_SECRET` (`DEMO_MODE=false` in production):
   ```dotenv
   DB_HOST=sqlXXX.infinityfree.com
   DB_PORT=3306
   DB_NAME=if0_XXXXXXX_krushi
   DB_USER=if0_XXXXXXX
   DB_PASS=your-db-password
   APP_SECRET=replace-with-64-char-random-hex
   DEMO_MODE=false
   ```
5. Upload to `htdocs/` via FTP / File Manager (NEVER upload `backend/vendor/`, `frontend/node_modules/`, or `docs/`):
   ```text
   htdocs/
   ├── .htaccess
   ├── .env
   ├── api.php
   ├── backend/
   │   ├── schema.sql
   │   └── src/          # PHP 8.4 pure-PDO sources only
   ├── index.html        # from frontend/dist/index.html
   └── assets/           # from frontend/dist/assets/
   ```
6. Note on `.htaccess` for `htdocs/`: when uploading `frontend/dist/*` directly into `htdocs/`, `index.html` and `assets/` sit at `htdocs/` root (`RewriteCond %{REQUEST_FILENAME} !-f` handles SPA fallback automatically). Also confirm free SSL (`Let's Encrypt` / InfinityFree SSL) is active so `kk_session` cookies carry the `Secure` flag.

## 3. Daily Encrypted Backup & Restore Drill

Because InfinityFree has no cron or offsite backup agent:

1. **Export daily:** Open `Backup` in the web app, enter a strong passphrase (≥ 6 chars), and click **Download Encrypted Backup** (`GET /v1/backup/export`). Save the `.kkbak` file off-device (e.g. Google Drive / USB). RPO = time since last owner download.
2. **Verify restore (drill):**
   - Decrypt locally in PHP (`Backup::decrypt($bytes, $passphrase)`) to obtain plain SQL.
   - Import the SQL dump via phpMyAdmin into a test/recovery database.
   - Confirm `bills`, `batches`, and `farmers` row counts match and `CHECK (qty_on_hand >= 0)` remains active.
   - Target RTO: **≤ 2 hours**.

## 4. Capacity, Limits & Monitoring

- **50,000 hits/day ceiling:** No polling loops exist in the frontend; dashboard and alerts load on demand. `.htaccess` caches `js/css/svg/png/woff2` for 7 days (`max-age=604800`).
- **5 GB disk cap:** Monitor the `Backup` screen's disk bar (`db_bytes / 5 GB`). Archive `bills`, `bill_items`, and `stock_movements` older than 2 years when usage approaches 4 GB.
- **Bot challenge:** InfinityFree enforces a JS-cookie bot challenge on non-browser clients, so external webhooks and server-to-server calls cannot hit `/v1/*`. WhatsApp bills and reminders use browser-initiated `wa.me` links and clipboard copy.

## 5. Security Checklist

- Passwords hashed with `password_hash(..., PASSWORD_DEFAULT)`.
- Sessions signed with HMAC-SHA256 (`APP_SECRET`) + 24 h `exp`; `shop_id` derived strictly from signed token + `users` table lookup, never from request bodies.
- Prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) across all queries.
- Direct HTTP access to `backend/`, `docs/`, `.env`, `compose.yaml`, and `phpunit.xml` blocked by `.htaccess`.
- `POST /v1/auth/demo-reset` disabled whenever `DEMO_MODE=false` (`403 demo_disabled`).
- Manual stock adjustments enforce written `reason` (≥ 5 chars) and append to `audit_log`.

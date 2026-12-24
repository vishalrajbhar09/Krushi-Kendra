# Krushi Kendra Company Central ERP — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the company-side Central ERP demo — real `register-shop` + `sync/handshake` ingestion from the existing retailer app, plus 3 seeded fake shops, powering cross-shop dashboards, catalog/schemes and distributor screens on localhost.

**Architecture:** Approach A from the spec: a second PHP 8.4 + pure-PDO app in `central/` with its own MySQL database `krushi_central` (shared MariaDB container, compose service `central` on port 8081), its own React SPA reusing `ui-tokens.css` verbatim. Sync is browser-mediated: the retailer SPA reads its `outbox_events`, POSTs them to the central's handshake (enriched payloads, per spec §6), acks on success. Central ingests idempotently on `(shop_id, event_id)`, updates rollups transactionally, and flags conflicts instead of rejecting (shop wins, central flags).

**Tech Stack:** PHP 8.4 + PDO + MariaDB 11.4 (zero server-side Composer deps; PHPUnit dev-only), React 19 + TypeScript + Vite + Vitest + Playwright.

**Spec:** `docs/superpowers/specs/2026-12-23-central-erp-design.md` (approved). Contract source of truth: `backend/src/Api/FutureController.php` (retailer's 501 stubs document the exact request/response shapes).

## Global Constraints

- PHP 8.4, pure PDO, **zero Composer dependencies on the server** (PHPUnit dev-only, `vendor/` gitignored, never deployed). Mirror the retailer's `backend/` pattern exactly.
- All central tables InnoDB `utf8mb4` / `utf8mb4_unicode_ci`, idempotent `CREATE TABLE IF NOT EXISTS`, every shop-scoped table keyed by `shop_id`.
- Contract shapes are fixed by `FutureController.php`: register-shop `{shop_name, gstin, owner_phone} → {shop_id, central_token}`; handshake `{shop_id, last_event_id, outbox_batch[]} → {acked_event_ids: int[], central_cursor: int}`; batch ≤100 events; uniform error envelope with `request_id`.
- Conflict policy: **never reject** ingest — flag `conflict_flag` + `conflict_reason` on the event row.
- UI: copy `docs/design/ui-tokens.css` **verbatim** to `central/frontend/src/styles/tokens.css`. Direction 01 shell (240 px sidebar, 72 px topbar, Fraunces KPI numbers), Direction 02 warm-paper accents. **English only** for the central (company staff; retailer keeps EN/HI) — scope call, documented in spec §6.
- **No polling** anywhere (central reads on navigation/manual refresh — demo budget discipline).
- Local ports: retailer `8080`, central `8081`, Vite dev `5173` (retailer) / `5174` (central). Seeded values: GSTIN `27AABCK1234F1Z5`, central admin `admin` / `secret`, fake-shop tokens derived from passphrase `demo-token` + shop number.
- `DEMO_MODE=true` locally; central demo-reset guarded exactly like the retailer's.
- Seeded fake shops are obviously synthetic (names like `Demo Agro Traders — Kanpur`); non-commercial demo data only.

## Review Focus

1. **Re-sync double counting** — clicking Sync twice must not inflate dashboards. → Task 3 `IngestTest::testResendIsIdempotentAndRollupUnchanged` + Task 11 e2e syncs twice and asserts the network total is unchanged after the second sync.
2. **Enriched payload breaking existing billing behavior** — Task 4 changes the `bill.created` payload written inside the billing transaction. → Task 4 step 1 rewrites `BillingTest`/`BillingIdempotencyTest` outbox assertions with the exact new keys first, and the full PHPUnit suite must stay green.
3. **Cross-origin handshake failing silently** — browser POSTs from `5173/8080` → `8081` need CORS + OPTIONS preflight. → Task 1 pins CORS in `central/public/index.php`; Task 3 `IngestTest::testCorsPreflightAndHandshakeOriginHeaders` asserts `Access-Control-Allow-Origin` on OPTIONS and on a real handshake response.
4. **GSTIN mismatch strands the real shop** — register-shop must match the seeded pending row's exact GSTIN or the e2e can never sync. → Task 2 `RegistryTest::testRegisterActivatesPendingShopByGstin` uses `27AABCK1234F1Z5` and asserts `pending → active` + token; Task 11 runs register before sync.
5. **Rollup drift** — `shop_daily_sales` disagreeing with `sync_events` after a partial/failed batch. → Task 3 `IngestTest::testEventAndRollupCommitAtomically` asserts a batch either lands both raw rows and rollup rows or neither (conflict-flagged events still roll up; thrown error rolls up nothing).

---

## File Structure

```
central/
├── phpunit.xml                 # dev-only, mirrors backend/phpunit.xml
├── composer.json               # dev-only PHPUnit (vendor/ gitignored)
├── schema.sql                  # krushi_central DDL
├── public/
│   ├── index.php               # front controller + CORS + auto-migrate/seed
│   └── .htaccess               # /v1/* and /api/* → index.php, block ../src
├── src/
│   ├── autoload.php            # PSR-4 (copy pattern from backend/src/autoload.php)
│   ├── Config.php  Database.php  Http.php  AppException.php  Router.php
│   ├── Auth.php                # admin tokens + shop central_token verification
│   ├── Bootstrap.php           # migrate() + seedDemo() + demoReset()
│   ├── Domain/{Registry,Ingest,Dashboards,Catalog}.php
│   ├── Api/{AuthController,IngestController,ReportController,CatalogController}.php
│   └── tests/{bootstrap.php,SchemaTest,RegistryTest,IngestTest,DashboardsTest,CatalogTest,SeedTest}.php
└── frontend/                   # Vite React SPA (own package.json, port 5174)
    └── src/{styles/tokens.css (verbatim), api/central.ts, i18n none (EN only),
             components/{Layout,LoginPage...}, pages/{LoginPage,DashboardPage,ShopsPage,CatalogPage,DistributorsPage,SyncEventsPage,FuturePage}, __tests__/}

backend/src/Domain/Billing.php       # MODIFY: enrich bill.created payload
backend/src/Domain/Crm.php           # MODIFY: udhaar.repayment event
backend/src/Domain/MiniStore.php     # MODIFY: mini_store.order event
backend/src/Api/IntegrationController.php + Router.php  # MODIFY: POST /v1/outbox/ack
frontend/src/api/centralSync.ts      # CREATE: register + sync + ack client
frontend/src/components/Header.tsx   # MODIFY: "Sync to Central" button
frontend/e2e/central-sync.spec.ts    # CREATE: cross-app e2e
compose.yaml                         # MODIFY: central service (8081)
```

---

### Task 1: Central skeleton — compose service, schema, front controller, health

**Files:**
- Create: `central/schema.sql`, `central/public/index.php`, `central/public/.htaccess`, `central/src/{autoload,Config,Database,Http,AppException,Router}.php`, `central/composer.json`, `central/phpunit.xml`, `central/tests/{bootstrap.php,SchemaTest.php}`
- Modify: `compose.yaml` (add `central` service), `.gitignore` (ignore `central/vendor/`, `central/composer.lock` is committed like backend's)

**Interfaces:**
- Consumes: retailer `backend/Dockerfile` image (`php:8.4-apache`, `WORKDIR /var/www/html`, AllowOverride All).
- Produces (later tasks depend on these): `KrushiKendra\Central\Config::fromEnv(array $env): self` (same constructor fields as retailer: `dbHost, dbPort, dbName, dbUser, dbPass, appSecret, demoMode`); `Database::pdo(): PDO` + `Database::transaction(callable): mixed` (deadlock retry 1213/40001, copy retailer); `Http::json(int, array): never`, `Http::error(string $code, string $msg, int $status, bool $retryable, string $requestId): never`, `Http::requestId(): string`, `Http::requestHeaders(): array<string,string>`, `Http::readJsonBody(): array`; `AppException(string $code, string $message, int $status, bool $retryable = false)`; `Router::normalizePath(string): string`, `Router::dispatch(string $method, string $path, PDO $pdo, Config $cfg, array $body, array $headers, array $query, array $cookies): array{status:int, body:array}`, `Router::handleForTest(...same): array{status:int, body:array}`; namespace root `KrushiKendra\Central`.

- [ ] **Step 1: Write the failing test**

`central/tests/SchemaTest.php`:
```php
public function testSchemaIsIdempotentAndInnoDBWithShopKey(): void {
    Bootstrap::migrate($this->pdo); Bootstrap::migrate($this->pdo); // no exception, no dup tables
    // assert tables exist: admin_users, shops, sync_events, shop_daily_sales, company_products, brands, schemes, distributors
    // assert sync_events engine=InnoDB and has UNIQUE key on (shop_id, event_id)
    // assert shop_daily_sales unique on (shop_id, day, category, brand)
}
public function testHealthEndpointOverApache(): void {
    // GET http://localhost/health inside the central container -> 200 {"status":"ok"}
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter SchemaTest` (after `composer install` in `central/` — dev-only)
Expected: FAIL — `central/` does not exist / class not found.

- [ ] **Step 3: Implement the skeleton**

- `compose.yaml` `central` service: same `build: ./backend`, `ports: ["8081:80"]`, `environment: DB_NAME: krushi_central` (rest copied from `php` service), `depends_on: mariadb: service_healthy`, `command:` overrides Apache docroot: `sh -c "sed -i 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html/central/public#' /etc/apache2/sites-available/000-default.conf && apache2-foreground"`.
- `central/schema.sql`: eight tables per spec §7. Pin: `sync_events(event_id BIGINT AUTO_INCREMENT, shop_id, event_type, payload_json LONGTEXT, client_bill_id VARCHAR(64) NULL, conflict_flag TINYINT DEFAULT 0, conflict_reason VARCHAR(64) NULL, received_at, UNIQUE uq_sync (shop_id, event_id), KEY idx_conflict (conflict_flag), KEY idx_client (shop_id, client_bill_id))`; `shop_daily_sales(shop_id, day DATE, category, brand, qty INT, gross DECIMAL(12,2), gst_total DECIMAL(12,2), udhaar_added DECIMAL(12,2), udhaar_repaid DECIMAL(12,2), bills_count INT, UNIQUE(shop_id, day, category, brand))`; `shops(shop_id PK, name, gstin, owner_phone, central_token_hash CHAR(64), status ENUM(pending,active,suspended), last_sync_at DATETIME NULL, created_at)`; `admin_users(admin_id PK, username UNIQUE, password_hash, full_name, role)`; `company_products(product_id PK, name, brand_id, category, gst_rate, mrp, sale_price, is_company_brand TINYINT)`; `brands(brand_id PK, name, is_company_brand TINYINT)`; `schemes(scheme_id PK, title, scope_type ENUM(brand,product), scope_id, scheme_type, value, starts_on, ends_on, highlight_eligible TINYINT)`; `distributors(distributor_id PK, name, type ENUM(company_depot,authorized_distributor), region, brands_json)`.
- `central/public/index.php`: requestId, `Config::fromEnv($_ENV + $_SERVER)`, PDO, `42S02` → `Bootstrap::migrate()` (+ seed when `admin_users` empty, Task 8 replaces stub), CORS headers (pin: `Access-Control-Allow-Origin` echoed from a whitelist of `http://localhost:5173`, `http://localhost:8080`, `http://127.0.0.1:5173`, `http://127.0.0.1:8080`; `Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key`; `Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS`; answer any `OPTIONS` with 204 and exit), route `GET /health` → `['status'=>200,'body'=>['status'=>'ok']]`, else `Router::dispatch`, `Http::json` / error envelope with `request_id`.
- Copy `Config/Database/Http/AppException/autoload` from `backend/src/` with namespace `KrushiKendra\Central` and `Config::fromEnv` default `DB_NAME` `krushi_central`. `Router` with `normalizePath`, `dispatch`, `handleForTest` (health only in Task 1).
- `central/composer.json` (require-dev phpunit ^11, identical autoload-dev to backend), `central/phpunit.xml`, `central/tests/bootstrap.php` (require autoload + vendor/autoload).

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose up -d central && docker compose exec central central/vendor/bin/phpunit --filter SchemaTest`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add central/ compose.yaml .gitignore
git commit -m "feat(central): skeleton, schema, CORS front controller, health"
```

---

### Task 2: Admin auth + register-shop (GSTIN match) + shop token

**Files:**
- Create: `central/src/Auth.php`, `central/src/Domain/Registry.php`, `central/src/Api/AuthController.php`, `central/tests/RegistryTest.php`
- Modify: `central/src/Router.php`, `central/src/Bootstrap.php` (seed one admin + pending `shop_1` row if empty)

**Interfaces:**
- Consumes: Task 1 `AppException`, `Http`, `Database`.
- Produces: `Auth::hashToken(string $token): string` (sha256 hex); `Auth::issueAdminToken(string $adminId, string $role, ?string $secret = null): string` (HMAC-SHA256 payload `{admin_id, role, iat, exp}` 24 h — copy retailer `Auth::issueToken` shape); `Auth::verifyAdminToken(PDO $pdo, string $token): array{admin_id, role}` (throws `401 unauthenticated`); `Auth::issueShopToken(string $shopId): string` (32 hex random) and `Auth::verifyShopToken(PDO $pdo, string $shopId, string $token): void` (hash_equals against `central_token_hash`, throws `401 invalid_shop_token`); `Registry::registerShop(PDO $pdo, array $req): array{shop_id: string, central_token: string}`; routes `POST /api/auth/register-shop` (public), `POST /v1/auth/login` (public, `{username,password} → {token, admin:{...}}`), `GET /v1/auth/me` (admin Bearer). Bootstrap seed: admin `admin`/`secret` (password_hash), pending `shop_1` named `Krushi Kendra Agro Services`, gstin `27AABCK1234F1Z5`.

- [ ] **Step 1: Write the failing test**

`central/tests/RegistryTest.php`:
```php
public function testRegisterActivatesPendingShopByGstin(): void {
    // seed: shop_1 pending, gstin 27AABCK1234F1Z5
    $res = Registry::registerShop($pdo, ['shop_name'=>'Krushi Kendra Agro Services','gstin'=>'27AABCK1234F1Z5','owner_phone'=>'9876543210']);
    // assert $res keys exactly [shop_id, central_token]; $res['shop_id'] === 'shop_1'
    // assert shops.status = 'active', central_token_hash === Auth::hashToken($res['central_token'])
    // assert Auth::verifyShopToken($pdo, 'shop_1', $res['central_token']) does not throw
}
public function testRegisterUnknownGstinRejected(): void
    // 422 shop_not_found; row count unchanged
public function testRegisterIsIdempotentPerGstin(): void
    // second register with same GSTIN returns same shop_id and a fresh token (old hash replaced), still active
public function testAdminLoginAndMeEndpoints(): void
    // POST /v1/auth/login admin/secret -> 200 token; GET /v1/auth/me with it -> 200 admin_id; wrong password -> 401; handshake-route guard: verifyShopToken with bad token -> 401
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter RegistryTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement Auth, Registry, AuthController, routes, seed**

`registerShop` flow: trim/validate three fields (`422 invalid_registration` if any empty) → `SELECT ... WHERE gstin = ? FOR UPDATE` → not found → `422 shop_not_found` → `issueShopToken`, `UPDATE shops SET status='active', central_token_hash=?, owner_phone=?` → return contract keys only.

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec central central/vendor/bin/phpunit --filter RegistryTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add central/
git commit -m "feat(central): admin auth, GSTIN register-shop, shop tokens"
```

---

### Task 3: `sync/handshake` ingest — idempotent, rollups, conflict flags

**Files:**
- Create: `central/src/Domain/Ingest.php`, `central/src/Api/IngestController.php`, `central/tests/IngestTest.php`
- Modify: `central/src/Router.php` (wire `POST /api/sync/handshake`, shop Bearer auth)

**Interfaces:**
- Consumes: Task 2 `Auth::verifyShopToken`.
- Produces: `Ingest::handshake(PDO $pdo, string $shopId, int $lastEventId, array $batch): array{acked_event_ids: int[], central_cursor: int}`; errors `422 batch_too_large` (>100), `422 invalid_event` (missing `event_id`/`event_type`/`payload_json` or non-int event_id), `401 invalid_shop_token` (router level), `404 shop_not_found` (unknown shop_id on handshake). Conflict reasons (strings): `duplicate_client_bill_id`, `credit_limit_breach`.

- [ ] **Step 1: Write the failing test**

`central/tests/IngestTest.php`:
```php
public function testHandshakeIngestsAndAcksMonotonicCursor(): void
    // batch of 2 bill.created events (event_id 1,2) -> acked [1,2], central_cursor 2
    // sync_events rows = 2, shops.last_sync_at not null
public function testResendIsIdempotentAndRollupUnchanged(): void
    // same batch again -> acked [1,2] again, sync_events still 2, shop_daily_sales sums unchanged
public function testBatchOver100Rejected(): void  // 101 events -> 422 batch_too_large, zero rows
public function testDuplicateClientBillIdFlaggedNotRejected(): void
    // same client_bill_id, different event_id -> acked, conflict_flag=1, reason duplicate_client_bill_id; rollup still updated once per event
public function testCreditSnapshotBreachFlagged(): void
    // payload udhaar_added 1200 with credit_snapshot {credit_limit:1000, udhaar_balance:0} -> flagged credit_limit_breach, ingest succeeds
public function testEventAndRollupCommitAtomically(): void
    // force failure mid-batch (invalid event after a valid one) -> neither raw rows nor rollup rows for the batch
    // conflict-flagged event still produces its rollup row
public function testCorsPreflightAndHandshakeOriginHeaders(): void
    // OPTIONS /api/sync/handshake with Origin http://localhost:5173 -> 204 + ACAO echoed
    // POST handshake response carries Access-Control-Allow-Origin
public function testUnknownShopOrBadTokenRejected(): void  // 404 / 401
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter IngestTest`
Expected: FAIL — class not found.

- [ ] **Step 3: Implement `Ingest::handshake`**

Single `Database::transaction`: verify shop active → validate batch (≤100, required keys, `payload_json` must be a JSON **string**) → for each event in `event_id` ASC order: skip-insert if `(shop_id, event_id)` exists (still ack) → else compute conflict flags (parse payload: `client_bill_id` duplicate check against `sync_events`; credit rule `udhaar_added > 0 && (credit_snapshot.udhaar_balance + udhaar_added) > credit_snapshot.credit_limit`) → insert `sync_events` (store decoded `client_bill_id` column) → if `event_type === 'bill.created'` upsert rollup rows **per line** (`qty/gross/gst_total/udhaar_added/bills_count += …` using payload `lines[]` and event `created_at` date); if `udhaar.repayment` → `udhaar_repaid +=` on that day's `(shop, category='Udhaar', brand='—')` row → update `shops.last_sync_at`, return `acked_event_ids` + `central_cursor = MAX(event_id)` for shop (0 if none). Router: `POST /api/sync/handshake` resolves shop Bearer via `Authorization` header → `shop_id` claim from token lookup (verify token against the `shop_id` in body; mismatch → 401).

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec central central/vendor/bin/phpunit --filter IngestTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add central/
git commit -m "feat(central): idempotent sync ingest with rollups and conflict flags"
```

---

### Task 4: Retailer outbox enrichment + `POST /v1/outbox/ack`

**Files:**
- Modify: `backend/src/Domain/Billing.php` (payload at the `bill.created` insert, line ~87), `backend/src/Domain/Crm.php` (`recordRepayment`), `backend/src/Domain/MiniStore.php` (`createOrder`, `advanceStep`), `backend/src/Api/IntegrationController.php` (add `ack`), `backend/src/Router.php` (wire `POST /v1/outbox/ack`), `backend/tests/BillingTest.php`, `backend/tests/BillingIdempotencyTest.php`
- Create: `backend/tests/OutboxSyncTest.php`

**Interfaces:**
- Consumes: existing outbox insert pattern; `Http::requestHeaders`.
- Produces (Task 5 + 3 depend on exact shapes): enriched `bill.created` payload keys — `bill_id, bill_no, total, gst_total, farmer_id, client_bill_id, billed_at (Y-m-d H:i:s), payment {cash, upi, card, udhaar}, credit_snapshot {credit_limit, udhaar_balance} (null farmer → null), lines [{product_name, category, brand, qty, rate, gst_rate, amount}]`. New events: `udhaar.repayment` → `{farmer_id, amount, mode, balance_after, at}`; `mini_store.order` → `{order_id, step, step_label, total_amount, farmer_name, at}`. Route `POST /v1/outbox/ack` body `{event_ids: int[]}` (≤100, `422 invalid_event_ids` otherwise) → `{acked: int}` marking `status='done'` for **that shop only** (tenant-scoped UPDATE). Note: route is `/v1/outbox/ack` (sibling of existing `GET /v1/outbox`) — resolves the spec's `/integrations/outbox/ack` typo against the real route table; documented deviation.

- [ ] **Step 1: Write the failing tests (update existing + new)**

- Update `BillingTest`/`BillingIdempotencyTest` outbox assertions: after `Billing::create`, fetch the `bill.created` row and assert the exact enriched key set above (line item for Urea carries `product_name`, `category`, `brand`, `qty`, `amount`; `payment` sums equal `total` within 0.05; `client_bill_id` equals request value).
- `OutboxSyncTest.php`:
```php
public function testRepaymentEmitsUdhaarRepaymentEvent(): void        // balance_after matches ledger
public function testMiniStoreOrderEmitsEventOnCreateAndAdvance(): void // step 1 then 2, payload.step updates
public function testAckMarksOnlyOwnShopEventsDone(): void             // ack [id1,id2] -> acked=2, status done; other shop's id in list ignored; unknown id ignored; >100 ids -> 422
public function testEnrichedPayloadStillIdempotentOnReplay(): void    // same client_bill_id replay -> stored response, exactly one bill.created row
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec php backend/vendor/bin/phpunit --filter 'BillingTest|OutboxSyncTest'`
Expected: FAIL (missing keys / missing event / missing route).

- [ ] **Step 3: Implement enrichment + ack**

In `Billing::create`'s transaction: after `applyLinesAndPayment`, `SELECT bi.*, p.name, p.category, p.brand FROM bill_items bi JOIN products p ... WHERE bi.shop_id=? AND bi.bill_id=?` and build `lines`; fetch farmer credit snapshot (`credit_limit, udhaar_balance` before charge — read the row value captured during `applyLinesAndPayment`; if unavailable re-select inside same tx before commit); `json_encode` with `JSON_THROW_ON_ERROR`. `Crm::recordRepayment` and `MiniStore` emit their events inside their existing transactions. `IntegrationController::ack` validates and runs the tenant-scoped UPDATE with `rowCount()` as `acked`.

- [ ] **Step 4: Run full backend suite**

Run: `docker compose exec php backend/vendor/bin/phpunit`
Expected: `OK` — all prior tests plus new ones green.

- [ ] **Step 5: Commit**

```bash
git add backend/
git commit -m "feat(retailer): enriched outbox payloads and outbox ack endpoint"
```

---

### Task 5: Retailer sync client + "Sync to Central" button

**Files:**
- Create: `frontend/src/api/centralSync.ts`, `frontend/src/__tests__/centralSync.test.ts`
- Modify: `frontend/src/components/Header.tsx` (button + handler)

**Interfaces:**
- Consumes: Task 4 routes (`GET /v1/outbox`, `POST /v1/outbox/ack`), Task 2 contract, `apiFetch` from `frontend/src/api/client.ts`, `GET /v1/auth/me` (`shop_name, gstin, phone` fields).
- Produces: `centralSync.ts` exports — `CENTRAL_URL: string` (`import.meta.env.VITE_CENTRAL_URL ?? 'http://localhost:8081'`); `registerShop(): Promise<{shop_id: string}>` (reads `/v1/auth/me`, POSTs register-shop, stores `{shop_id, central_token}` under localStorage key `kk_central`); `syncToCentral(): Promise<{synced: number, acked: number}>` (register if absent → `GET /v1/outbox` → map rows `{event_id, event_type, payload_json: JSON.stringify(row.payload), created_at}` → POST handshake `{shop_id, last_event_id: 0, outbox_batch}` with `Authorization: Bearer <central_token>` → POST `/v1/outbox/ack` with returned `acked_event_ids`); `getCentralRegistration(): {registered: boolean}`.

- [ ] **Step 1: Write the failing test**

`frontend/src/__tests__/centralSync.test.ts`:
```ts
test('registerShop stores token from register-shop contract', ...) // mock fetch: /v1/auth/me -> {shop_name,gstin,phone}; register -> {shop_id, central_token}; assert localStorage.kk_central
test('syncToCentral maps payload to string and acks returned ids', ...) // outbox row payload object -> payload_json typeof string; handshake body shape exact; ack called with acked_event_ids; returns {synced:2, acked:2}
test('syncToCentral surfaces handshake ApiError without acking', ...)  // 401 -> throws, ack NOT called
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd frontend && npm test -- --run centralSync`
Expected: FAIL — module missing.

- [ ] **Step 3: Implement `centralSync.ts` + Header button**

Button label `Sync to Central`, placed in `Header` top-actions before `+ New Bill`; disabled while in flight; success toast `Synced N events to Central`; failure → persistent error toast with the ApiError code. No polling; one-shot action only.

- [ ] **Step 4: Run test to verify it passes + build**

Run: `cd frontend && npm test -- --run && npm run build`
Expected: all green.

- [ ] **Step 5: Commit**

```bash
git add frontend/
git commit -m "feat(retailer): sync-to-central client and header action"
```

---

### Task 6: Central dashboards domain + endpoints

**Files:**
- Create: `central/src/Domain/Dashboards.php`, `central/src/Api/ReportController.php`, `central/tests/DashboardsTest.php`
- Modify: `central/src/Router.php`

**Interfaces:**
- Consumes: Task 3 rollup tables + `sync_events`.
- Produces (Task 9/10 render these): `Dashboards::overview(PDO): array{net_sales: float, bills_count: int, udhaar_outstanding: float, active_shops: int, conflicts_open: int}`; `Dashboards::salesTrend(PDO, string $from, string $to): array<int, {day: string, gross: float, bills: int}>`; `Dashboards::shopLeague(PDO): array<int, {shop_id, name, net_sales, bills, last_sync_at, status}>` (net_sales DESC); `Dashboards::categoryShare(PDO, string $from, string $to)` and `brandShare(...)` → `[{label, gross, pct}]` (pct of total, 1 decimal); `Dashboards::syncHealth(PDO): array<int, {shop_id, name, status, last_sync_at, events_ingested, conflicts}>`; `Dashboards::conflictJournal(PDO, int $limit = 50): array<int, {shop_id, event_id, event_type, conflict_reason, received_at, payload}>`. Routes (admin Bearer): `GET /v1/dashboard/overview|sales-trend|shop-league|category-share|brand-share`, `GET /v1/sync-health`, `GET /v1/conflicts`. `udhaar_outstanding = SUM(udhaar_added) - SUM(udhaar_repaid)` across rollups. `pct` returns 0.0 when total is 0.

- [ ] **Step 1: Write the failing test**

`central/tests/DashboardsTest.php`:
```php
public function testOverviewMathAcrossTwoShops(): void
    // ingest shop A: 1000 gross (2 lines: Fertilizers 600 / Seeds 400), udhaar_added 300
    // ingest shop B: 500 gross, udhaar.repayment 100
    // overview: net_sales 1500, bills_count 2, udhaar_outstanding 200, active_shops 2
public function testShopLeagueOrdersBySalesAndListsAllShops(): void  // A before B; pending shop present with 0
public function testCategoryAndBrandSharesSumTo100(): void           // 60.0 / 40.0; empty range -> all pct 0.0, no div-by-zero
public function testSyncHealthAndConflictJournal(): void            // flagged event appears with reason; events_ingested counts raw rows
public function testDashboardRoutesRequireAdminAuth(): void          // no token -> 401; admin token -> 200
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter DashboardsTest`
Expected: FAIL.

- [ ] **Step 3: Implement Dashboards + ReportController + routes**

All queries aggregate `shop_daily_sales` / `sync_events` only (never recompute from payloads). Admin auth guard in Router for `/v1/dashboard/*`, `/v1/sync-health`, `/v1/conflicts`.

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec central central/vendor/bin/phpunit --filter DashboardsTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add central/
git commit -m "feat(central): dashboard aggregates, sync health, conflict journal"
```

---

### Task 7: Catalog, schemes, distributors + deferred-order 501 stub

**Files:**
- Create: `central/src/Domain/Catalog.php`, `central/src/Api/CatalogController.php`, `central/tests/CatalogTest.php`
- Modify: `central/src/Router.php`, `central/src/Bootstrap.php` (seed reference rows: 2 company brands + 1 competitor brand, 6 products, 2 schemes, 3 distributors)

**Interfaces:**
- Consumes: Task 1 schema.
- Produces: `Catalog::listProducts(PDO, ?string $brandId = null): array` (every row includes `brand_name, is_company_brand, highlighted: bool` — `highlighted = EXISTS(scheme WHERE scope matches AND highlight_eligible=1 AND CURDATE() BETWEEN starts_on AND ends_on)`); `Catalog::listSchemes(PDO): array`; `Catalog::listDistributors(PDO, ?string $region = null, ?string $brandId = null): array`; route `POST /api/orders/pool` → **501** `not_implemented` with a `contract` block (same shape convention as retailer `FutureController`). Routes (admin): `GET /v1/catalog/products|schemes`, `GET /v1/distributors`.

- [ ] **Step 1: Write the failing test**

`central/tests/CatalogTest.php`:
```php
public function testCompetitorBrandNeverHidden(): void
    // response contains company brand rows AND competitor brand rows; competitor rows highlighted=false
public function testActiveCompanySchemeSetsHighlightedFlag(): void      // in-window scheme -> highlighted true; expired scheme -> false
public function testDistributorFiltersByRegionAndBrand(): void          // region filter narrows; brand filter matches brands_json
public function testOrderPoolingStubReturns501Contract(): void          // POST /api/orders/pool -> 501, error.code not_implemented, body has 'contract'
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter CatalogTest`
Expected: FAIL.

- [ ] **Step 3: Implement Catalog + stub + seed rows**

Neutrality is a query property: `listProducts` never filters by `is_company_brand` — flag only. Stub mirrors retailer `FutureController` pattern (uniform envelope + `contract` key + note "reserved for a future phase").

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec central central/vendor/bin/phpunit --filter CatalogTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add central/
git commit -m "feat(central): catalog, schemes, distributors, order-pool 501 stub"
```

---

### Task 8: Central seeder — 3 fake shops through the real ingest path

**Files:**
- Create: `central/tests/SeedTest.php`
- Modify: `central/src/Bootstrap.php` (`seedDemo(PDO): void`, `demoReset(PDO): void` guarded by `DEMO_MODE`), `central/src/Api/AuthController.php` (add `POST /v1/auth/demo-reset`), `central/src/Router.php`, `central/public/index.php` (auto-seed when `admin_users` empty — replaces Task 1 stub hook)

**Interfaces:**
- Consumes: Tasks 2–3 (`Registry` seed rows, `Ingest::handshake`).
- Produces: `Bootstrap::seedDemo(PDO): void` — idempotent; creates admin `admin`/`secret` if absent; pending `shop_1` (GSTIN `27AABCK1234F1Z5`); 3 active fake shops (`shop_f1..f3`, names `Demo Agro Traders — Kanpur`, `Demo Farm Supply — Nashik`, `Demo Kisan Mart — Indore`, `central_token_hash = Auth::hashToken('demo-token' . n)`), each with 30 days of generated `bill.created` (1–4 bills/day, 1–3 lines across seeded categories/brands, occasional `udhaar.repayment`) written **through `Ingest::handshake`** in batches ≤100. Deterministic generation (fixed seed value, e.g. `mt_srand(20261223)`).

- [ ] **Step 1: Write the failing test**

`central/tests/SeedTest.php`:
```php
public function testSeedCreatesNetworkThroughRealIngest(): void
    // seedDemo -> 3 active fake shops + pending shop_1 + admin exists
    // each fake shop: sync_events > 50, shop_daily_sales rows > 0, last_sync_at not null
public function testSeedIsIdempotent(): void   // run twice -> same counts, no duplicate admin/shops
public function testDemoResetGuardedByDemoMode(): void  // DEMO_MODE=false -> 403 demo_disabled; true -> wipes seeded events, keeps admin
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec central central/vendor/bin/phpunit --filter SeedTest`
Expected: FAIL.

- [ ] **Step 3: Implement seedDemo + demo-reset route**

Generator writes events as arrays and calls `Ingest::handshake` per ≤100-event batch (never direct INSERT into `sync_events` — the ingest path must be exercised, per spec §6). `demoReset` truncates `sync_events`, `shop_daily_sales`, resets fake shops' `last_sync_at`, restores pending `shop_1`; keeps `admin_users`.

- [ ] **Step 4: Run full central suite**

Run: `docker compose exec central central/vendor/bin/phpunit`
Expected: `OK` — Schema, Registry, Ingest, Dashboards, Catalog, Seed all green.

- [ ] **Step 5: Commit**

```bash
git add central/
git commit -m "feat(central): deterministic demo seeder through ingest path"
```

---

### Task 9: Central frontend shell, login, dashboard

**Files:**
- Create: `central/frontend/{package.json,tsconfig.json,vite.config.ts,index.html}`, `central/frontend/src/{main.tsx,App.tsx,styles/tokens.css,styles.css,api/central.ts,components/{Layout.tsx,ProtectedRoute.tsx},pages/{LoginPage.tsx,DashboardPage.tsx},__tests__/{setup.ts,login.test.tsx,dashboard.test.tsx}}`
- Modify: none outside `central/frontend/`

**Interfaces:**
- Consumes: `docs/design/ui-tokens.css` (copied **verbatim**), Task 2 `POST /v1/auth/login`, Task 6 dashboard endpoints.
- Produces: `central.ts` — `centralFetch<T>(path, init?): Promise<T>` (Bearer `kk_central_admin` token from localStorage, same error-envelope parsing as retailer `apiFetch`, **no** Idempotency-Key); `VITE_CENTRAL_URL ?? ''` (same-origin in prod build, `http://localhost:8081` in dev proxy — pin `vite.config.ts` server.port **5174**, proxy `/v1` + `/api` → `http://localhost:8081`). Layout: 240 px sidebar (nav: Dashboard, Shops, Catalog & Schemes, Distributors, Sync Events, Future), 72 px topbar with `Krushi Kendra Central` Fraunces wordmark + logout. Login: Direction 02 warm-paper hero (`COMPANY CENTRAL · MULTI-BRAND NETWORK`) + refined form (admin/secret).

- [ ] **Step 1: Write the failing tests**

`login.test.tsx`: renders welcome → fills admin/secret → mocked login returns token → dashboard heading visible, `localStorage.kk_central_admin` set.
`dashboard.test.tsx`: mocked `GET /v1/dashboard/overview` + `shop-league` + `category-share` → asserts KPI values render (`₹1,500`-style `fmtInr`), league rows ordered, share percentages present; **asserts no `setInterval` in the module** (grep-style check over rendered tree is enough: mock timers not used).

- [ ] **Step 2: Run test to verify it fails**

Run: `cd central/frontend && npm test -- --run`
Expected: FAIL — missing modules.

- [ ] **Step 3: Implement shell, login, dashboard page**

Tokens verbatim (`diff` against `docs/design/ui-tokens.css` must be empty). Dashboard: 4 KPI cards (Fraunces `kk-num`), CSS bar trend (no chart library), category/brand share rows, shop league table — all from Task 6 endpoints, loaded on mount + manual `Refresh` only.

- [ ] **Step 4: Run tests + build**

Run: `cd central/frontend && npm test -- --run && npm run build`
Expected: green; `diff docs/design/ui-tokens.css central/frontend/src/styles/tokens.css` → identical.

- [ ] **Step 5: Commit**

```bash
git add central/frontend/
git commit -m "feat(central): frontend shell, admin login, network dashboard"
```

---

### Task 10: Central frontend remaining pages

**Files:**
- Create: `central/frontend/src/pages/{ShopsPage,CatalogPage,DistributorsPage,SyncEventsPage,FuturePage}.tsx`, `central/frontend/src/__tests__/pages.test.tsx`
- Modify: `central/frontend/src/App.tsx`, `central/frontend/src/components/Layout.tsx` (routes)

**Interfaces:**
- Consumes: Task 6/7 endpoints + `GET /v1/auth/me`.
- Produces: rendered screens per spec §6 — **ShopsPage**: registry table (name, GSTIN, status pill `pending/active/simulated`, last sync, events ingested, conflicts count), `Open retailer app to sync →` link (`http://localhost:8080`), fake shops carry a `SIMULATED` pill; **CatalogPage**: products table with `highlighted` badge and **all brands present**, schemes table, distributors table on the DistributorsPage with region/brand filters; **SyncEventsPage**: two tabs — raw ingest log (event_id, shop, type, received_at) and conflict journal (reason pill, payload peek); **FuturePage**: deferred features list with the `POST /api/orders/pool` 501 contract shown as "reserved".

- [ ] **Step 1: Write the failing test**

`pages.test.tsx` — one test per page with mocked fetch: ShopsPage shows `SIMULATED` pill and `Open retailer app to sync`; CatalogPage lists competitor brand row; DistributorsPage filter call fires with region; SyncEventsPage renders conflict reason `duplicate_client_bill_id`; FuturePage shows `501 · not_implemented`.

- [ ] **Step 2: Run test to verify it fails**

Run: `cd central/frontend && npm test -- --run pages`
Expected: FAIL.

- [ ] **Step 3: Implement the five pages**

Follow retailer page patterns (`PurchasePage`, `AutomationsPage`): on-demand load, no polling, pills/KPI/table components from `styles.css`.

- [ ] **Step 4: Run tests + build**

Run: `cd central/frontend && npm test -- --run && npm run build`
Expected: green.

- [ ] **Step 5: Commit**

```bash
git add central/frontend/
git commit -m "feat(central): shops, catalog, distributors, sync events, future pages"
```

---

### Task 11: Cross-app e2e — register, sync, dashboard live

**Files:**
- Create: `frontend/e2e/central-sync.spec.ts`
- Modify: `frontend/playwright.config.ts` (only if a second baseURL/webServer entry is needed; prefer absolute `http://localhost:8081` URLs inside the spec)

**Interfaces:**
- Consumes: everything: compose stack (retailer 8080 + central 8081 + seeded admin), Task 5 button, Task 8 seeder + demo-reset.
- Produces: the demo's proof — one spec, three tests.

- [ ] **Step 1: Write the failing spec**

`frontend/e2e/central-sync.spec.ts`:
```ts
test('register + sync flows a real bill into the central dashboard', async ({ page }) => {
  // central: POST /v1/auth/demo-reset (admin token) for determinism
  // retailer: login owner/secret -> create a bill (Urea, cash) -> click "Sync to Central"
  // expect toast /Synced \d+ events to Central/
  // central: login admin/secret -> Dashboard -> expect the bill total visible in network KPI (net_sales includes it)
});
test('second sync does not double count', async ({ page }) => {
  // click Sync twice -> central net_sales identical after both
});
test('central shows seeded network and simulated badges', async ({ page }) => {
  // Shops page: 3 fake shops with SIMULATED pill; shop_1 active after the sync test's registration (run demo-reset first to restore pending)
});
```

- [ ] **Step 2: Run spec to verify it fails**

Run: `cd frontend && npx playwright test e2e/central-sync.spec.ts`
Expected: FAIL (button/endpoint missing).

- [ ] **Step 3: Fix wiring only (no new features)**

Expected fixes if red: CORS origin list, `VITE_CENTRAL_URL`, docroot, token storage keys. Anything structural → stop and report.

- [ ] **Step 4: Run full verification**

Run:
```bash
docker compose exec php backend/vendor/bin/phpunit
docker compose exec central central/vendor/bin/phpunit
cd frontend && npm test -- --run && npm run build && npx playwright test
cd ../central/frontend && npm test -- --run && npm run build
```
Expected: all green (retailer 42+ tests, central suite, both frontends, 4+ Playwright specs).

- [ ] **Step 5: Commit**

```bash
git add frontend/e2e/central-sync.spec.ts frontend/playwright.config.ts
git commit -m "test: cross-app register/sync/dashboard e2e"
```

---

## Self-review notes (resolved during writing)

- **Spec §7 typo:** spec says `POST /integrations/outbox/ack`; the real route table is `/v1/*` — plan pins `POST /v1/outbox/ack` (sibling of existing `GET /v1/outbox`), deviation noted in Task 4.
- **Central i18n:** spec never promised EN/HI for the central — plan pins English-only (documented above under Global Constraints).
- **Register-shop data source:** `GET /v1/auth/me` already returns `shop_name` + `gstin` + `phone` (retailer `AuthController::me`) — no retailer endpoint needed for registration payload.

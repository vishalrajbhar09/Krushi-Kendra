# Krushi Kendra Retailer ERP Implementation Plan — InfinityFree (PHP 8.4 + MySQL)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the standalone, shop-isolated Krushi Kendra Retailer ERP described in `AC7CB1C7027E2524F201A1A41F4B061B-Krushi_Kendra_ERP_Features_Guide.pdf`, following `docs/design/krushi-kendra-design.md` (InfinityFree edition).

**Architecture:** PHP 8.4 front controller (`api.php` + `.htaccess`) serving REST/JSON under `/v1` and the built React SPA, backed by one MySQL 8.0 / MariaDB 11.4 InnoDB database per shop. Pure PDO with **zero Composer dependencies on the server**. Domain classes run bill/batch/Udhaar changes in one InnoDB transaction with `SELECT ... FOR UPDATE` row locks. Because InfinityFree has **no cron, no daemons, no SSH, and blocks non-browser API clients**, scheduled work is a **request-triggered lazy drain** over `jobs`/`outbox_events`, and WhatsApp is **owner-initiated from the browser** (`wa.me` / copy text), not server-to-server.

**Tech Stack:** PHP 8.4 + PDO (MySQL 8.0 / MariaDB 11.4), PHPUnit 11 (dev only), Composer only for dev tooling; React 19 + TypeScript + Vite + Vitest + Playwright; local Docker Compose (`php:8.4-apache`, `mariadb:11.4`) for dev/test; FTP / InfinityFree File Manager for deployment.

**Specs:** `docs/design/krushi-kendra-requirements.md` and `docs/design/krushi-kendra-design.md` (read both before starting), plus `krushi-kendra-architecture.html`.

---

## Global Constraints (InfinityFree)

- **Hosting:** InfinityFree free — PHP 8.4, MySQL 8.0 / MariaDB 11.4, 5 GB disk, **50,000 hits/day**, free SSL, FTP/File Manager, `.htaccess`. **No** Python/Node, long-running processes, cron, SSH, Composer/npm on server, remote MySQL, `mail()`, or non-browser HTTP clients (JS-cookie bot challenge).
- **Deploy:** build frontend locally (`npm run build`); upload `api.php`, `.htaccess`, `backend/src/`, `backend/schema.sql`, and `frontend/dist/` via FTP. Zero server-side package installation.
- **Scale:** 200–500 bills/day/shop, 3× seasonal peak (1,500/day), 1–3 terminals, 5–10 DB write QPS, 40–80 read QPS, ~1–2 GB/year within 5 GB; **≤12 browser requests/bill ≈ 18,000 hits/day** at peak.
- **Latency:** bill p99 < **300 ms**; product/barcode lookup p99 < **100 ms**; dashboard p99 < **500 ms**. **No polling loops** — load dashboard on demand.
- **Availability/durability:** 4 h browser Cash/UPI offline with zero committed-data loss (local RPO = 0, RTO ≤ 60 s); committed MySQL data never lost; **manual owner-exported encrypted backup** (RPO = last export, RTO ≤ 2 h via phpMyAdmin import).
- **Consistency:** strong ACID InnoDB for bill ↔ batch stock ↔ Udhaar; read-your-writes; best-effort lazy automations & WhatsApp drafts.
- **Tenancy/security:** every table has `shop_id`; derive `shop_id` from signed session token, never from request body; per-shop password auth (scrypt + salt), HTTPS free SSL, GSTIN/licences on invoices, farmer WhatsApp opt-in consent, immutable `audit_log` for manual stock changes.
- **Guardrails:** expired batches (`expiry_date <= CURDATE()`) blocked from POS; ≤45-day near-expiry prioritized FEFO; credit limit reached → **Credit Hold**; suggestions **never auto-order**; stock added only after GRN verification; mandatory written reason (`>= 5` chars) on stock adjustments.
- **API contract:** `/v1/*` REST/JSON; cursor pagination (`limit` default 50, max 100); `Idempotency-Key` (24 h TTL) on `POST /v1/bills`, `/v1/bills/{id}/return`, `/v1/grn`; uniform error envelope `{"error":{"code","message","request_id","retryable"}}`.
- **Forbidden:** daemons, cron-dependent correctness, server-to-server WhatsApp/WebSocket/socket calls, Redis, Kafka/Celery/Airflow, sharding, replicas, cache tier, microservices, payment-gateway settlement, Composer runtime deps.

## UI Design Contract (mandatory for Phase B)

Before writing any frontend code, read:
1. `docs/design/krushi-kendra-ui-design.md` — screen-by-screen spec, component contracts, layout, accessibility rules and acceptance checklist.
2. `docs/design/ui-tokens.css` — exact color/typography/geometry tokens and base primitives; copy to `frontend/src/styles/tokens.css` and use verbatim.
3. `krushi-kendra-ui-preview.html` — static visual reference showing Direction 01 "Refined" (sage `#e8eee5`, white cards, deep forest `#104320`, Fraunces KPI numbers, Hanken Grotesk body, Geist Mono eyebrows, 240 px sidebar, 72 px topbar, 4 KPI cards, 8+4 content grid) plus Direction 02 "Earth" warm-paper (`#ece5d7`, `#fbf8f0`, `#3e4420`, `#a8a173`) for login hero, season strip and invoices.

**Visual rules:** no dark theme, no neon gradients, no polling intervals, no fake WhatsApp "Sent" labels, no auto-order buttons, expired batches never visually selectable, EN/HI toggle persists in `localStorage`, WCAG AA contrast and ≥44 px touch targets, zero server-side package installs (`index.html` loads Google Fonts with local fallbacks for offline POS).

## Review Focus (5 messy inputs pinned by tests)

1. **Two counters bill the last unit of the same batch** → `SELECT ... FOR UPDATE` serializes; stock never negative; second gets remaining FEFO batch or `422 out_of_stock`. Task 4 (`testConcurrentBillsNeverOversellBatch`).
2. **Offline Cash/UPI bill replayed after reconnect (or browser retry)** → exactly one bill, one stock deduction, one Udhaar entry. Task 4 (`testClientBillIdReplayIsIdempotent`) + Task 12 (`offline queue replays once`).
3. **Expired / near-expiry batch forced into POS** → expired rejected `422 expired_batch` even when `batch_id` explicit; ≤45-day sorts first. Task 3 (`testFefoPicksEarliestUnexpiredAndSkipsExpired`) + Task 4 (`testExplicitExpiredBatchRejected`).
4. **Offline Udhaar exceeds credit limit on replay** → `409 credit_hold` plus operator-visible `billing.conflict` outbox row; never silently over-draw. Task 5 (`testCreditHoldBlocksBillAndRepaymentRestoresLimit`) + Task 8 (`testOfflineReplayCreditHoldSurfacesAlert`).
5. **WhatsApp unavailable / no cron** → bill still saved & printed; draft stays in `outbox_events` for owner to send from browser; lazy drain ≤10 items / ≤2 s, throttled ≥60 s/shop, DLQ after 3 attempts. Task 8 (`testLazyDrainDedupLeaseBackoffDlq`) + Task 10 (`testWhatsappDraftFailureDoesNotFailBill`).

---

## Phase A — Backend core (Tasks 1–10)

### Task 1: Dev environment, MySQL schema & PDO transaction layer

**Files:**
- Create: `compose.yaml`, `.env.example`, `phpunit.xml`, `backend/schema.sql`, `backend/src/Config.php`, `backend/src/Database.php`, `backend/src/Bootstrap.php`, `backend/src/Http.php`, `backend/tests/bootstrap.php`, `backend/tests/DatabaseTest.php`
- Test: `backend/tests/DatabaseTest.php`

**Interfaces:**
- `Config::fromEnv(array $env): self` (reads `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_SECRET`, `DEMO_MODE`, `DB_PORT`).
- `Database::__construct(Config $config)`, `pdo(): PDO` (ERRMODE_EXCEPTION, emulate prepares = false, utf8mb4, `STRICT_TRANS_TABLES`), `transaction(callable $fn): mixed` (`beginTransaction` / `commit` / `rollBack`, retries deadlock `1213` up to 2× with jitter).
- `Bootstrap::migrate(PDO $pdo): void` (idempotent — executes `schema.sql` statements, safe to re-run), `seedDemo(PDO $pdo): void`, `resetDemoData(PDO $pdo): void` (clears business tables, keeps `shops` row).
- `Http::json(int $status, array $payload): never`, `Http::error(string $code, string $message, int $status = 400, bool $retryable = false): never`, `Http::cursor(array $rows, int $limit, string $idColumn): array`.
- `AppException extends RuntimeException` with `code`, `status`, `retryable`.

**Schema (`backend/schema.sql`):** all InnoDB `utf8mb4` tables from §5 of `docs/design/krushi-kendra-design.md`, **every table with `shop_id`**: `shops`, `users`, `products` (`UNIQUE(shop_id, sku)`, `UNIQUE(shop_id, barcode)`, `FULLTEXT(name, crop_tags)`), `batches` (`KEY idx_batches_fefo (shop_id, product_id, expiry_date, qty_on_hand)`, `CONSTRAINT chk_qty CHECK (qty_on_hand >= 0)`), `stock_movements`, `bills` (`UNIQUE(shop_id, bill_no)`, `UNIQUE(shop_id, client_bill_id)`), `bill_items`, `farmers`, `udhaar_entries`, `suppliers`, `purchase_orders`, `grns`, `grn_lines`, `expenses`, `idempotency_keys` (`PRIMARY KEY (shop_id, idempotency_key)`), `outbox_events`, `jobs` (`UNIQUE(dedup_key)`, `lease_owner`, `lease_until`), `audit_log`. Use MariaDB-11.4/MySQL-8-compatible DDL (`CHECK`, `FULLTEXT`, `SELECT ... FOR UPDATE SKIP LOCKED` all supported).

- [ ] **Step 1: Write the failing test**

```php
public function testSchemaEnablesStockCheckAndIsIdempotent(): void {
    Bootstrap::migrate($this->pdo);
    Bootstrap::migrate($this->pdo); // safe to re-run
    $this->assertSame('InnoDB', self::fetchOne("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batches'")['ENGINE']);
    $this->expectException(PDOException::class);
    $this->pdo->exec("INSERT INTO batches (shop_id,batch_id,product_id,batch_no,expiry_date,qty_on_hand) VALUES ('shop_1','b_neg','p_1','B1','2027-01-01',-1)");
}
```

Also test `transaction()` rolls back on exception and `resetDemoData()` preserves the `shops` row.

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose up -d && docker compose exec php vendor/bin/phpunit --filter DatabaseTest`
Expected: FAIL (missing classes).

- [ ] **Step 3: Implement schema & DB layer**

`compose.yaml` starts `mariadb:11.4` (healthcheck) + `php:8.4-apache` with pdo_mysql and Composer-installed PHPUnit in `backend/` (dev only; `vendor/` never uploaded to InfinityFree). `schema.sql` is the single source of truth.

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec php vendor/bin/phpunit --filter DatabaseTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add compose.yaml .env.example phpunit.xml backend/schema.sql backend/src backend/tests
git commit -m "feat: PHP 8.4 + MariaDB dev stack, InnoDB schema and PDO transaction layer"
```

### Task 2: Front controller, auth, shop tenancy & error contract

**Files:**
- Create: `api.php`, `.htaccess`, `backend/src/Router.php`, `backend/src/Auth.php`, `backend/src/ShopContext.php`, `backend/src/Api/AuthController.php`, `backend/tests/AuthTest.php`
- Modify: `backend/src/Http.php`, `backend/src/Bootstrap.php`
- Test: `backend/tests/AuthTest.php`

**Interfaces:**
- `Auth::hashPassword(string $password): string` (`password_hash` PASSWORD_DEFAULT / scrypt-compatible bcrypt-argon; no extra deps), `Auth::verify(string $password, string $hash): bool`, `Auth::issueToken(string $shopId, string $userId): string` (HMAC-SHA256 signed JSON with `exp` 24 h), `Auth::authenticate(PDO $pdo, string $bearer): ShopContext`.
- `ShopContext` (readonly): `shopId`, `userId`, `role`; `ShopContext::fromRequest(PDO $pdo)` reads `Authorization: Bearer …` or `kk_session` cookie; throws `AppException('unauthenticated', ..., 401)`.
- `Router::dispatch(string $method, string $path, PDO $pdo, ShopContext $ctx): array`.

- [ ] **Step 1: Write the failing test**

```php
public function testLoginAndTenantScoping(): void {
    $r = $this->request('POST', '/v1/auth/login', ['username'=>'owner','password'=>'wrong']);
    $this->assertSame(401, $r['status']);
    $this->assertSame('invalid_credentials', $r['body']['error']['code']);
    $r = $this->request('POST', '/v1/auth/login', ['username'=>'owner','password'=>'secret']);
    $this->assertSame(200, $r['status']);
    $this->assertSame('shop_1', $r['body']['shop_id']);
    $this->assertSame(401, $this->request('GET', '/v1/auth/me', [], ['Authorization'=>'Bearer bad'])['status']);
}
```

- [ ] **Step 2: Run test to verify it fails** — `docker compose exec php vendor/bin/phpunit --filter AuthTest` → FAIL (404 / missing router).

- [ ] **Step 3: Implement auth & router**

`api.php` boots Config/Database/Bootstrap, parses JSON body, calls `Router::dispatch` and emits `Http::json` or `Http::error` with `request_id` (`bin2hex(random_bytes(8))`). `.htaccess`: rewrite `/v1/*` → `api.php`, deny access to `backend/`, cache `frontend/dist/assets/` via `Cache-Control`. Endpoints: `POST /v1/auth/login`, `POST /v1/auth/logout`, `GET /v1/auth/me`, `POST /v1/auth/demo-reset` (guarded by `DEMO_MODE=true`). Every SQL query filters by `$ctx->shopId`; never use a `shop_id` field from the request body.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: PHP front controller, shop login, tenancy and error envelope"`

### Task 3: Products, batches & FEFO allocation

**Files:**
- Create: `backend/src/Domain/Inventory.php`, `backend/src/Api/ProductController.php`
- Test: `backend/tests/FefoTest.php`

**Interfaces:**
- `Inventory::allocateFefo(PDO $pdo, ShopContext $ctx, string $productId, int $qty, string $today): array` — returns `[['batch_id'=>..., 'expiry_date'=>..., 'qty'=>...]]`; throws `AppException('out_of_stock', 422)`.
- `Inventory::searchProducts(PDO $pdo, ShopContext $ctx, ?string $query, ?string $category, ?string $cursor, int $limit): array`; `Inventory::nearExpiryBatches(PDO $pdo, ShopContext $ctx, int $days = 45): array`.

- [ ] **Step 1: Write the failing test**

```php
public function testFefoPicksEarliestUnexpiredAndSkipsExpired(): void {
    $this->seedBatches(['b_exp'=>'2020-01-01:10', 'b_soon'=>'2026-12-30:3', 'b_later'=>'2027-06-30:20']);
    $alloc = Inventory::allocateFefo($this->pdo, $this->ctx, 'p_1', 5, '2026-12-23');
    $this->assertSame([['b_soon', 3], ['b_later', 2]], array_map(fn($a)=>[$a['batch_id'],$a['qty']], $alloc));
}
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

`ORDER BY expiry_date ASC, received_at ASC` using `idx_batches_fefo`, `WHERE expiry_date > :today AND qty_on_hand > 0`. `searchProducts` uses `MATCH(name, crop_tags) AGAINST (? IN BOOLEAN MODE)` when `$query` given, joins aggregate stock and `MIN(expiry_date)`, keyset cursor (`base64_encode(id)`), `limit` clamped to 1..100.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: FEFO allocation and product search"`

### Task 4: Billing & GST engine (atomic InnoDB transaction + idempotency)

**Files:**
- Create: `backend/src/Domain/Billing.php`, `backend/src/Api/BillController.php`, `backend/src/PrintForms.php`
- Modify: `backend/src/Domain/Inventory.php`, `backend/src/Api/AuthController.php` (route wiring)
- Test: `backend/tests/BillingTest.php`, `backend/tests/BillingIdempotencyTest.php`

**Interfaces:**
- `Billing::create(PDO $pdo, ShopContext $ctx, array $req, ?string $idemKey): array` → `['bill_id','bill_no','total','gst_total','udhaar_added','remaining_credit_limit','print_payload']`.
- `Billing::edit`, `Billing::delete`, `Billing::returnBill`; `PrintForms::buildPayload(PDO $pdo, ShopContext $ctx, string $billId): array` (A4 GST tax invoice with GSTIN/licences + 80 mm thermal slip).

- [ ] **Step 1: Write the failing tests**

```php
public function testBillDeductsBatchesWritesMovementsAndGst(): void {
    $res = Billing::create($this->pdo, $this->ctx, $this->sampleBill(qty:2, rate:265, gstRate:0.05), 'k1');
    $this->assertEquals(556.5, $res['total']);
    $this->assertSame(8, (int)$this->scalar("SELECT qty_on_hand FROM batches WHERE batch_id='b_1'"));
    $this->assertSame(1, (int)$this->scalar("SELECT COUNT(*) FROM stock_movements WHERE type='sale'"));
}
public function testExplicitExpiredBatchRejected(): void { /* AppException code='expired_batch', status=422 */ }
public function testClientBillIdReplayIsIdempotent(): void { /* same client_bill_id, different keys -> 1 bill */ }
public function testConcurrentBillsNeverOversellBatch(): void { /* 2 sequential transactions for final unit -> 1 success + 1 out_of_stock */ }
```

Plus `testIdempotencyKeyReplayReturnsStoredResponse`, `testSameKeyDifferentBodyReturns422`, `testEditDeleteAndFullReturnReverseStockAndUdhaar`.

- [ ] **Step 2: Run tests to verify they fail** → FAIL.
- [ ] **Step 3: Implement**

Inside `Database::transaction()` with `START TRANSACTION`: dedupe `idempotency_keys` (same `request_hash` → stored response, else `422 idempotency_conflict`) and `UNIQUE(shop_id, client_bill_id)`; for each line with explicit `batch_id`, `SELECT ... FOR UPDATE` that batch and reject `expiry_date <= CURDATE()` (`422 expired_batch`), else `Inventory::allocateFefo` followed by `SELECT ... FOR UPDATE` on chosen batches; decrement `qty_on_hand` (`CHECK` is DB backstop); compute GST (default tax-inclusive at `gst_rate`); if `udhaar_amount > 0`, check `Crm::checkCreditLimit` (Task 5, stub inline until then) → `409 credit_hold`; insert `bills`, `bill_items`, `stock_movements(sale)`, `udhaar_entries`, `outbox_events('bill.created')`, `idempotency_keys` (`expires_at = NOW() + INTERVAL 24 HOUR`). Edit/delete/return reverse the same rows + compensating entries in one transaction. Cap transaction time well below 300 ms.

- [ ] **Step 4: Run tests to verify they pass** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: atomic GST billing with FEFO locks, idempotency and returns"`

### Task 5: Farmer CRM & Udhaar ledger

**Files:**
- Create: `backend/src/Domain/Crm.php`, `backend/src/Api/FarmerController.php`
- Modify: `backend/src/Domain/Billing.php` (use `Crm::checkCreditLimit`)
- Test: `backend/tests/UdhaarTest.php`

**Interfaces:**
- `Crm::createFarmer`, `Crm::recordRepayment`, `Crm::checkCreditLimit(PDO, ShopContext, string $farmerId, float $additional): float` (returns remaining limit, throws `AppException('credit_hold', 409)`), `Crm::syncCreditHold`, `Crm::queueReminder` (requires `consent_whatsapp = 1`, enqueues `outbox_events('udhaar.reminder')`).

- [ ] **Step 1: Write the failing test**

```php
public function testCreditHoldBlocksBillAndRepaymentRestoresLimit(): void {
    $f = Crm::createFarmer($this->pdo, $this->ctx, ['name'=>'Rameshwar','credit_limit'=>1000,'consent_whatsapp'=>1]);
    Billing::create($this->pdo, $this->ctx, $this->sampleBill(farmerId:$f['farmer_id'], udhaar:800), 'k1');
    try { Billing::create($this->pdo, $this->ctx, $this->sampleBill(farmerId:$f['farmer_id'], udhaar:300), 'k2'); $this->fail(); }
    catch (AppException $e) { $this->assertSame('credit_hold', $e->code); $this->assertSame(409, $e->status); }
    Crm::recordRepayment($this->pdo, $this->ctx, $f['farmer_id'], 500, 'cash');
    $this->assertEquals(0, Crm::checkCreditLimit($this->pdo, $this->ctx, $f['farmer_id'], 300));
}
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

Farmer fields: name, mobile, village, preferred_language, crops, acreage, `consent_whatsapp`, `credit_limit`, `udhaar_balance`, `credit_hold`. Every charge/repayment inserts `udhaar_entries` and updates `udhaar_balance` in the same bill transaction; `syncCreditHold` sets `credit_hold = 1` when `udhaar_balance >= credit_limit`.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: farmer CRM, Udhaar ledger and credit hold"`

### Task 6: Stock entry, mandatory-reason adjustments & bulk CSV import

**Files:**
- Create: `backend/src/Api/StockController.php`
- Modify: `backend/src/Domain/Inventory.php`
- Test: `backend/tests/StockCsvTest.php`

**Interfaces:**
- `Inventory::recordOpeningStock`, `Inventory::adjustStock(PDO, ShopContext, array $req): array` (`reason` ≥5 chars, `reason_required`), `Inventory::importStockCsv(PDO, ShopContext, string $csv): array` → `['inserted'=>int,'failed_rows'=>[...]]`, `Inventory::csvTemplate(): string`.

- [ ] **Step 1: Write the failing test**

```php
public function testAdjustmentRequiresReasonAndWritesAudit(): void {
    try { Inventory::adjustStock($this->pdo, $this->ctx, ['batch_id'=>'b_1','delta_qty'=>-2,'reason'=>'']); $this->fail(); }
    catch (AppException $e) { $this->assertSame('reason_required', $e->code); }
    $r = Inventory::adjustStock($this->pdo, $this->ctx, ['batch_id'=>'b_1','delta_qty'=>-2,'reason'=>'leakage']);
    $this->assertSame(8, $r['qty_on_hand']);
    $this->assertSame('leakage', $this->scalar("SELECT reason FROM audit_log WHERE action='adjustment'"));
}
public function testCsvImportIsTransactional(): void { /* bad row -> 0 inserted, failed_rows has line no */ }
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

Validate `reason` min 5 chars; write `stock_movements` + `audit_log(actor_id)` in one transaction. CSV columns: `name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate`. Cap 5 MB / 5,000 rows; validate all rows first, then insert all-or-nothing in one transaction.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: barcode stock entry, audited adjustments and CSV import"`

### Task 7: Multi-brand procurement, POs, GRN & purchase suggestions

**Files:**
- Create: `backend/src/Domain/Procurement.php`, `backend/src/Api/PurchaseController.php`
- Test: `backend/tests/GrnTest.php`

**Interfaces:**
- `Procurement::compareSuppliers(PDO, ShopContext, string $productId): array` (price, freight, MOQ, delivery days, schemes; company depot flagged but never hidden), `suggestPurchases(PDO, ShopContext): array` (read-only low-stock + lowest landed cost), `createPo`, `receiveGrn(PDO, ShopContext, array $req): array`.

- [ ] **Step 1: Write the failing test**

```php
public function testGrnAddsStockOnlyAfterBatchExpiryVerification(): void {
    $before = $this->qty('p_1');
    try { Procurement::receiveGrn($this->pdo, $this->ctx, ['po_id'=>'po_1','lines'=>[['product_id'=>'p_1','batch_no'=>'B9','expiry_date'=>'','received_qty'=>10]]]); $this->fail(); }
    catch (AppException $e) { $this->assertSame('invalid_grn_line', $e->code); }
    $this->assertSame($before, $this->qty('p_1'));
    $res = Procurement::receiveGrn($this->pdo, $this->ctx, $this->validGrn());
    $this->assertSame(1, $res['batches_added']);
    $this->assertSame($before + 10, $this->qty('p_1'));
}
public function testSuggestionsNeverCreatePo(): void { /* suggestions exist, purchase_orders count unchanged */ }
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

PO statuses `draft|submitted|dispatched|received`. GRN validates every line has non-empty `batch_no`, valid future `expiry_date`, `received_qty > 0`, and product in the PO; inserts `grns`, `grn_lines`, `batches`, `stock_movements(purchase)`, updates supplier payable and enqueues `outbox_events('grn.received')` in one transaction. Landed cost = unit price + freight/MOQ-adjusted share; neutral ranking with company depot flag.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: neutral multi-brand compare, POs, GRN and read-only suggestions"`

### Task 8: Request-triggered lazy job drain, outbox/DLQ & encrypted backup export

**Files:**
- Create: `backend/src/Jobs.php`, `backend/src/Domain/Backup.php`, `backend/src/Api/IntegrationController.php`
- Modify: `backend/src/Router.php` (call `Jobs::drain` once per authenticated request, throttled)
- Test: `backend/tests/JobsOutboxTest.php`, `backend/tests/BackupTest.php`

**Interfaces:**
- `Jobs::enqueue(PDO, ShopContext, string $type, string $dedupKey, string $scheduledFor, array $payload): void` (`INSERT IGNORE` on `UNIQUE(dedup_key)`).
- `Jobs::outboxEnqueue(PDO, ShopContext, string $eventType, array $payload): int`; `Jobs::replayOfflineBill(PDO, ShopContext, array $req, string $idemKey): array`.
- `Jobs::drain(PDO, ShopContext): int` — **no daemon**: on authenticated request, if `>= 60 s` since last drain for this shop, claim due rows with `SELECT ... FOR UPDATE SKIP LOCKED`, process ≤10 items / ≤2 s total, backoff + jitter, 3 attempts → `status='dlq'`.
- `Backup::exportEncrypted(PDO $pdo, string $passphrase, callable $streamOut): void` (streams SQL dump encrypted with `openssl_encrypt` AES-256-GCM using `openssl` extension); `Backup::restore(PDO $pdo, string $plainSql): void`.

- [ ] **Step 1: Write the failing tests**

```php
public function testOfflineReplayCreditHoldSurfacesAlert(): void {
    try { Jobs::replayOfflineBill($this->pdo, $this->ctx, $this->overLimitOfflineBill, 'k1'); $this->fail(); }
    catch (AppException $e) { $this->assertSame('credit_hold', $e->code); }
    $this->assertSame(1, (int)$this->scalar("SELECT COUNT(*) FROM outbox_events WHERE event_type='billing.conflict'"));
}
public function testLazyDrainDedupLeaseBackoffDlq(): void { /* dedup_key insert twice -> 1 row; 3 failures -> dlq */ }
public function testBackupExportRestoreRoundtrip(): void { /* export -> wipe tables -> restore -> bill count matches */ }
```

- [ ] **Step 2: Run test to verify they fail** → FAIL.
- [ ] **Step 3: Implement**

`Jobs::drain` is the **replacement for cron and background workers**; never block a bill request (≤2 s budget, skip if bill requests active, throttled ≥60 s/shop). `outbox_events` hold WhatsApp drafts, conflicts, and future sync events; DLQ is visible in Automations UI for manual owner action. `Backup::exportEncrypted` streams `CREATE TABLE`/`INSERT` statements via PDO and encrypts to the HTTP response (`GET /v1/backup/export`, passphrase supplied by owner in the UI), so no file is written on the server. Verify `CHECK` constraints and integrity on restore.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: request-triggered job drain, outbox/DLQ and encrypted backup export"`

### Task 9: Dashboard, alerts, reports & the 5 automations

**Files:**
- Create: `backend/src/Domain/Reports.php`, `backend/src/Domain/Automations.php`, `backend/src/Api/ReportController.php`
- Test: `backend/tests/ReportsAutomationsTest.php`

**Interfaces:**
- `Reports::dashboard(PDO, ShopContext, string $date): array`, `Reports::alerts(PDO, ShopContext): array`, `Reports::financialReport(PDO, ShopContext, string $from, string $to): array`, `Reports::dailyClosingSummary(PDO, ShopContext, string $date): array`, `Reports::exportCsv(PDO, ShopContext, string $from, string $to): string`.
- `Automations::buildClosingSummary`, `buildUdhaarReminders`, `expiryGuardStatus`, `buildDraftPos`, `buildCropCampaigns` — all return **draft payloads**, never send messages and never submit POs.

- [ ] **Step 1: Write the failing test**

```php
public function testFinancialReportMath(): void {
    $r = Reports::financialReport($this->pdo, $this->ctx, '2026-12-01', '2026-12-31');
    $this->assertEquals(5000, $r['net_sales']);
    $this->assertEquals(800, $r['operating_expenses']);
    $this->assertEquals($r['estimated_gross_margin'] - 800, $r['operating_profit']);
    $this->assertEquals(1200, $r['outstanding_udhaar']);
}
public function testRemindersAndCampaignsRespectConsent(): void { /* only consent_whatsapp=1 farmers */ }
public function testDraftPosAreNeverSubmitted(): void { /* created as status='draft' */ }
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

SQL aggregations scoped by `shop_id` over `bills`, `bill_items`, `stock_movements`, `udhaar_entries`, `expenses`; CSV export via `fputcsv`. Automations generate drafts into `jobs`/`outbox_events`, drained only on authenticated browser requests (Task 8). Expiry guard is always enforced inline in billing/FEFO (Tasks 3–4).

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: dashboard, alerts, financial reports and lazy automation drafts"`

### Task 10: WhatsApp draft adapter, print forms & Voice Enquiry backend

**Files:**
- Create: `backend/src/Domain/Integrations.php`, `backend/src/Domain/Assistant.php`, `backend/src/Api/VoiceController.php`
- Modify: `backend/src/PrintForms.php`
- Test: `backend/tests/IntegrationsTest.php`

**Interfaces:**
- `Integrations::buildBillDraft(PDO, ShopContext, string $billId): array` → `['text','wa_url'=>'https://wa.me/<mobile>?text=<urlencoded>','pdf_html']`; `Integrations::buildReminderDraft(...): array`. **No outbound HTTP from PHP.**
- `Assistant::answerEnquiry(PDO, ShopContext, string $question, string $lang): array` → `['cards'=>[...], 'reply_text'=>..., 'stale'=>false]`.
- `PrintForms::renderA4Invoice(PDO, ShopContext, string $billId): string`, `render80mmSlip(...): string`.

- [ ] **Step 1: Write the failing test**

```php
public function testAnswerEnquiryReturnsStockAndUdhaarCards(): void {
    $r = Assistant::answerEnquiry($this->pdo, $this->ctx, 'Urea stock', 'en');
    $this->assertSame('stock', $r['cards'][0]['type']);
    $r = Assistant::answerEnquiry($this->pdo, $this->ctx, 'Rameshwar udhaar', 'hi');
    $this->assertSame('udhaar', $r['cards'][0]['type']);
}
public function testWhatsappDraftFailureDoesNotFailBill(): void { /* bill still committed; outbox row status='failed', attempts=1 */ }
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement**

`wa.me` links + copy-text/copy-PDF drafts (browser-initiated send; avoids InfinityFree's JS-cookie bot challenge). A4 tax invoice includes GSTIN, shop licences, party, line items, GST breakdown; 80 mm thermal slip HTML/text. `Assistant::answerEnquiry` parses EN/HI keywords into stock, price, expiry, or Udhaar card queries; browser Web Speech API supplies voice input/output; return explicit unavailability rather than fabricated data.

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: WhatsApp draft links, print forms and voice enquiry backend"`

---

## Phase B — Frontend (Tasks 11–13)

### Task 11: Frontend shell, login, i18n, guided tour & dashboard

**Files:**
- Create: `frontend/package.json`, `frontend/tsconfig.json`, `frontend/vite.config.ts`, `frontend/index.html`, `frontend/src/main.tsx`, `frontend/src/App.tsx`, `frontend/src/styles.css`, `frontend/src/api/client.ts`, `frontend/src/i18n/{en.ts,hi.ts,index.ts}`, `frontend/src/components/{Layout.tsx,Header.tsx,NotificationBell.tsx,GuideTour.tsx,ProtectedRoute.tsx}`, `frontend/src/pages/{LoginPage.tsx,DashboardPage.tsx}`
- Test: `frontend/src/__tests__/{i18n.test.ts,login.test.tsx}`

**Interfaces:**
- `apiFetch<T>(path, options?)` (adds `Idempotency-Key` when passed, Bearer token, uniform error toast); `useI18n()`; `GuideTour` (7 steps, replayable); `ProtectedRoute`.

- [ ] **Step 1: Write the failing tests**

```ts
test('language toggle switches to Hindi and persists across reload', () => { /* localStorage.lang === 'hi' */ });
test('login stores token and redirects to dashboard', async () => { /* ... */ });
```

- [ ] **Step 2: Run tests to verify they fail** — `cd frontend && npm test -- --run` → FAIL.

- [ ] **Step 3: Implement shell to the UI design contract**

Copy `docs/design/ui-tokens.css` → `frontend/src/styles/tokens.css` and implement `LoginPage` + app shell + `DashboardPage` per `docs/design/krushi-kendra-ui-design.md` §§3–4 and `krushi-kendra-ui-preview.html`: 240 px white sidebar (Fraunces `Krushi Kendra` wordmark + mono `RETAILER ERP`, nav items Dashboard → Backup, footer Help/7-Step Tour, EN/HI, Logout, `shop_1 · Standalone`), 72 px topbar (date + Fraunces `Good afternoon, <Owner>`, global search `[F2]`, Offline Safe badge, `हिंदी`, NotificationBell, `+ New Bill`, avatar), 4 quiet KPI cards with Fraunces 36 px numbers, 8+4 content grid (Cash/UPI/Udhaar bar chart + category shares + Today's Tasks; warm-paper Market & Season card with season-line SVG + Near-Expiry ≤45 Days + Credit Hold). Vite proxy `/v1` → `http://127.0.0.1:8080` in dev; `frontend/dist` uploaded to InfinityFree `htdocs/`. **No polling intervals** — dashboard loads on mount and on manual refresh.

- [ ] **Step 4: Run tests to verify they pass** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: frontend shell, login, i18n, tour and dashboard"`

### Task 12: POS billing UI, split payments, voice billing & offline-safe queue

**Files:**
- Create: `frontend/src/pages/PosPage.tsx`, `frontend/src/components/PrintPreview.tsx`, `frontend/src/components/WhatsappDraftButton.tsx`, `frontend/src/offline/queue.ts`
- Modify: `frontend/src/api/client.ts`, `frontend/src/App.tsx`
- Test: `frontend/src/__tests__/pos.test.tsx`, `frontend/e2e/billing.spec.ts`, `frontend/e2e/offline.spec.ts`

**Interfaces:**
- `OfflineBillQueue` (IndexedDB/localStorage keyed by `client_bill_id`), `flushQueue(): Promise<{sent:string[];conflicts:string[];failed:string[]}>`.

- [ ] **Step 1: Write the failing tests**

```ts
test('expired batch is not selectable and F9 submits the bill', async () => { /* ... */ });
test('offline queue replays once with same client_bill_id', async () => { /* ... */ });
```

- [ ] **Step 2: Run tests to verify they fail** — `cd frontend && npm test -- --run && npx playwright test` → FAIL.

- [ ] **Step 3: Implement POS to the UI design contract**

Follow `docs/design/krushi-kendra-ui-design.md` §4 screen 3 and `krushi-kendra-ui-preview.html#v-pos`: 3-column `pos-grid` (product catalog with category pills, `F2` barcode/search and product cards; center bill table with FEFO batch/expiry/qty/rate/GST/amount; right split-payment panel with Cash/UPI Ref/Card/Udhaar, farmer Quick Add, Fraunces grand total, `F9 · Save & Print`, `A4 + 80 mm Preview`, `WhatsApp draft ↗`). Expired products never displayed or selectable (dim/blocked card only in catalog reference); amber `Offline Safe — Cash/UPI only` banner with queued count disables Udhaar/Card; red `409 credit_hold` / `422 expired_batch` / `billing.conflict` banners and toasts. Bills queue with UUID `client_bill_id` + `Idempotency-Key` and flush in batches ≤10 with jitter. A4 uses Direction 02 warm-paper `#fbf8f0` + `#3e4420` ink + GSTIN/licences; 80 mm thermal is monochrome compact; `window.print()` with `@media print` hiding app chrome. Run E2E against local Docker stack (InfinityFree bot challenge blocks automated external requests).

- [ ] **Step 4: Run tests to verify they pass** — `cd frontend && npm test -- --run && npx playwright test e2e/billing.spec.ts e2e/offline.spec.ts` → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: POS billing, split payments and offline-safe queue"`

### Task 13: Inventory, CRM, procurement, reports, automations, Voice AI & Mini-Store UI

**Files:**
- Create: `frontend/src/pages/{InventoryPage.tsx,FarmersPage.tsx,PurchasePage.tsx,ReportsPage.tsx,AutomationsPage.tsx,VoicePage.tsx,MiniStorePage.tsx,BackupPage.tsx}`
- Modify: `frontend/src/App.tsx`
- Test: `frontend/e2e/operations.spec.ts`

**Interfaces:**
- Consumes endpoints from Tasks 5–10 + Mini-Store (`POST /v1/mini-store/orders`, `PATCH /v1/mini-store/orders/{id}` through the 7-step fulfilment workflow) + `GET /v1/backup/export`.

- [ ] **Step 1: Write the failing E2E test**

```ts
test('CSV import, Udhaar repayment, GRN, backup export and mini-store 7-step fulfilment', async () => { /* ... */ });
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.
- [ ] **Step 3: Implement pages**

Implement screens 4–12 of `docs/design/krushi-kendra-ui-design.md` using the shared components and tokens, matching the corresponding views in `krushi-kendra-ui-preview.html`: Inventory (tabs, 4 KPI cards, batch table with Healthy / Near Expiry / Expired pills, CSV template + upload, mandatory adjustment reason modal); Farmers & Udhaar (farmer table, Credit Hold pill, ledger, Cash/UPI repayment, consent-gated `Open wa.me draft ↗`); Purchase & GRN (neutral supplier comparison with Company Depot flag, read-only suggestions, GRN verification); Reports (4 KPI cards, brand-wise sales, CSV export); Automations (5 lazy cards with `GENERATED ON REQUEST` labels + outbox/DLQ table, no "Sent" state); Voice Enquiry (mic + text → stock/price/expiry/udhaar cards); Mini-Store (warm-paper product cards, 7-step progress stepper, owner-confirmed `Advance step →`); Backup (warm-paper card with passphrase + encrypted dump download + disk bar against 5 GB).

- [ ] **Step 4: Run test to verify it passes** → PASS.
- [ ] **Step 5: Commit** — `git commit -m "feat: inventory, CRM, procurement, reports, automations, voice, mini-store and backup UI"`

---

## Phase C — Hardening & handoff (Task 14)

### Task 14: Backup drill, InfinityFree deployment runbook, future sync stubs & full verification

**Files:**
- Create: `docs/runbook.md`, `backend/src/Api/FutureController.php`, `backend/tests/FullFlowTest.php`
- Modify: `README.md`, `backend/src/Router.php`, `backend/src/Config.php`

**Interfaces:**
- Reserved 501 stubs `POST /api/auth/register-shop` and `POST /api/sync/handshake` with documented request/response contract and `501 not_implemented` error envelope.

- [ ] **Step 1: Write the failing test**

```php
public function testFullShopDayFlow(): void { /* login -> CSV import -> split bill -> repayment -> GRN -> report -> encrypted backup/restore */ }
public function testFutureSyncHooksReturnDocumented501(): void {
    $this->assertSame(501, $this->request('POST','/api/sync/handshake',[])['status']);
}
```

- [ ] **Step 2: Run test to verify it fails** → FAIL.

- [ ] **Step 3: Harden & document**

`docs/runbook.md`: local Docker dev commands; InfinityFree FTP upload layout (`htdocs/api.php`, `htdocs/.htaccess`, `htdocs/backend/src/`, `htdocs/assets/` from `frontend/dist`); create MySQL DB + user in InfinityFree control panel and set `Config` credentials; enable free SSL; `.htaccess` cache headers; daily owner backup drill (export encrypted dump → verify phpMyAdmin restore → RTO measurement); 50,000 hits/day monitor; archive >2-year-old rows before 5 GB disk cap; note that non-browser clients/webhooks are blocked by the bot challenge. Security pass: password hashing, session token HMAC + expiry, `shop_id` from session only, prepared statements throughout, `audit_log` immutability, demo-reset guard.

- [ ] **Step 4: Run full verification**

```bash
docker compose exec php vendor/bin/phpunit
cd frontend && npm test -- --run && npx playwright test
```
Expected: ALL PASS; `Bootstrap::migrate()` idempotent on an existing DB.

- [ ] **Step 5: Commit** — `git add docs/runbook.md README.md backend frontend && git commit -m "chore: hardening, InfinityFree runbook and full verification"`

---

## Self-Review

- **Spec coverage:** login/tenancy (T2), i18n/tour (T11), dashboard/alerts/graphs (T9/T11), POS/GST/split/returns/voice-billing/F9/print (T4/T10/T12), FEFO/expiry/barcode/CSV/adjustments (T3/T6/T13), multi-brand compare/PO/GRN/suggestions (T7/T13), CRM/Udhaar/credit-hold/repayments/reminders (T5/T8/T13), reports/expenses (T9/T13), Mini-Store 7-step fulfilment (T13), lazy automations + WhatsApp drafts (T8/T9/T10/T13), voice enquiry (T10/T13), offline safe + idempotency (T4/T8/T12), manual encrypted backup (T8/T14), future central hooks (T14), architecture diagram (already updated).
- **Type consistency:** `Config`, `Database`, `Bootstrap`, `Http`, `AppException`, `ShopContext`, `Auth`, `Router`, `Inventory::allocateFefo`, `Billing::create`, `Crm::checkCreditLimit`, `Procurement::receiveGrn`, `Jobs::drain`, `Jobs::replayOfflineBill`, `Backup::exportEncrypted`, `Reports::financialReport`, `Assistant::answerEnquiry`, `Integrations::buildBillDraft`, `OfflineBillQueue` are defined once in their producing task and consumed verbatim afterwards.
- **InfinityFree fit:** zero server-side package installs, zero daemons/cron, zero polling, zero server-to-server HTTP, ≤18k hits/day at peak, ~1–2 GB/year within 5 GB, manual encrypted backup via admin download.

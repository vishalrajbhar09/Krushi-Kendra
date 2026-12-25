# Farmer Login (Farmer Portal) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Farmers log in to the retailer app with mobile + PIN and see only their own data: udhaar dashboard, bills, farmer schemes, profile.

**Architecture:** A `role: farmer` variant of the existing signed session token (no new auth library). All farmer data lives in the retailer DB behind `/v1/farmer/*` routes; a single role guard in the Router keeps farmer and staff sessions fully isolated. The frontend branches on `session.role` to render a small dedicated portal instead of the retailer shell.

**Tech Stack:** PHP 8.4 + PDO/MariaDB (zero Composer runtime deps), React 19 + Vite, PHPUnit, Vitest, Playwright. No new dependencies.

**Spec:** `docs/superpowers/specs/2026-12-24-farmer-login-design.md`

## Global Constraints

- Retailer app only: change nothing under `central/`. (Spec §0, §5)
- No new npm/Composer dependencies. (Spec §7)
- `docs/design/ui-tokens.css` must remain byte-identical to `frontend/src/styles/tokens.css` (verify with `diff`).
- No polling / `setInterval` anywhere; data loads on mount and on user action. (Spec §3)
- No OTP, SMS, WhatsApp sending. (Spec §7)
- All new UI strings go through `frontend/src/i18n/en.ts` AND `hi.ts` (same key set in both). (Spec §3)
- Tokens/sessions: reuse `Auth::issueToken()` / `Auth::authenticate()` unchanged in signature. Farmer tokens carry `role='farmer'` and `user_id = farmer_id`.
- For farmer sessions, `ShopContext::$userId` carries the `farmer_id`; `ShopContext` class is not modified.
- Failed farmer login is always `401 invalid_credentials` (never reveals whether the mobile exists). PIN format is 4–6 digits (`/^\d{4,6}$/`).
- Deterministic seeding: existing `mt_srand(20261223)` behavior and `INSERT IGNORE` idempotency preserved.
- Test commands (run from repo root):
  - PHPUnit: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit`
  - Vitest: `cd frontend && npm test -- --run`
  - Build: `cd frontend && npm run build`
  - E2E: `cd frontend && npx playwright test` (stack must be up)
  - Tokens: `diff docs/design/ui-tokens.css frontend/src/styles/tokens.css`

## Review Focus

Each item is a failure mode no single happy-path test catches; the owning task's test pins it.

1. **`Auth::authenticate()` validates sessions against the `users` table** — a farmer token would 401 on every request unless the `role='farmer'` claim branches to the `farmers` table. → Task 2, `testFarmerTokenAuthenticatesAgainstFarmersTable`.
2. **Role guard leaks** — a farmer session reaching retailer routes (`GET /v1/products`) or a staff session reaching `/v1/farmer/*` must be 403, not 200 or 404. → Task 3, `testFarmerForbiddenFromRetailerRoutes` + `testStaffForbiddenFromFarmerRoutes`.
3. **Cross-farmer data leak** — bills/dashboard must filter by `farmer_id` from the *session*, never from query input; a farmer must never see another farmer's rows even if they tamper with params. → Task 3, `testBillsScopedToSessionFarmer`.
4. **PIN creation abuse** — mismatched/non-digit `pin_confirm` must 422 without setting `pin_hash`, and an unknown mobile must behave identically to a wrong PIN (no enumeration). → Task 2, `testFirstLoginPinValidation` + `testUnknownMobileMatchesWrongPinResponse`.
5. **Rate limit never trips / never sticks** — 5 failures → `429 retryable`, and a correct login afterwards must succeed (counter cleared). → Task 2, `testRateLimitAfterFiveFailures` and `testSuccessfulLoginClearsAttempts`.
6. **Stale schemes in the farmer portal** — seeded schemes use `CURDATE()`-relative windows so the demo never shows an empty schemes screen; expired schemes excluded by the query. → Task 4 (`SeedTest`) + Task 3 (`testSchemesExcludeExpired`).
7. **Farmer session rendering the retailer shell** — frontend must branch on `role` before `Layout` mounts, or farmers see POS/inventory nav. → Task 6, `testFarmerSessionRendersPortalNotRetailerShell`.

---

### Task 1: Schema — farmer PIN columns, login_attempts, local schemes table

**Files:**
- Modify: `backend/schema.sql`
- Modify: `backend/src/Bootstrap.php` (`migrate()`)
- Test: `backend/tests/FarmerPortalTest.php` (new file; migration test only in this task)

**Interfaces:**
- Consumes: `Bootstrap::migrate(PDO)` existing pattern (reads `schema.sql`, then runs idempotent `ALTER ... IF NOT EXISTS` statements for pre-existing dev DBs — mirror the central `audience` migration pattern).
- Produces (relied on by Tasks 2–4):
  - `farmers.pin_hash VARCHAR(255) NULL`, `farmers.pin_set_at DATETIME NULL`
  - table `login_attempts(attempt_id BIGINT AUTO_INCREMENT PK, mobile VARCHAR(20), ip VARCHAR(45) NOT NULL DEFAULT '', attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_attempts (mobile, ip, attempted_at))`
  - table `schemes` identical to central's (`scheme_id` PK, `title`, `scope_type ENUM('brand','product')`, `scope_id`, `scheme_type`, `value DECIMAL(12,2)`, `starts_on DATE`, `ends_on DATE`, `highlight_eligible TINYINT(1) DEFAULT 1`, `audience ENUM('shop','farmer') NOT NULL DEFAULT 'shop'`, `KEY idx_schemes_scope (scope_type, scope_id)`), InnoDB utf8mb4

- [ ] **Step 1: Write the failing migration test**

In new `backend/tests/FarmerPortalTest.php`, following the `AuthTest::setUp()` pattern (same config/migrate/resetDemoData/seedDemo — but note: seedDemo changes in Task 4, so for now the existing seed is fine):

```php
public function testMigrateAddsFarmerPinColumnsIdempotently(): void
{
    // columns exist after migrate()
    $cols = $this->pdo->query("SHOW COLUMNS FROM farmers LIKE 'pin_hash'")->fetchAll();
    $this->assertNotEmpty($cols);
    $cols = $this->pdo->query("SHOW COLUMNS FROM farmers LIKE 'pin_set_at'")->fetchAll();
    $this->assertNotEmpty($cols);
    // second run must not throw
    Bootstrap::migrate($this->pdo);
    Bootstrap::migrate($this->pdo);
    $this->assertTrue(true);
}

public function testMigrateCreatesLoginAttemptsAndSchemesTables(): void
{
    foreach (['login_attempts', 'schemes'] as $table) {
        $stmt = $this->pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        $this->assertNotEmpty($stmt->fetchAll(), "missing table {$table}");
    }
}
```

- [ ] **Step 2: Run to verify failure**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerPortalTest`
Expected: FAIL — `SHOW COLUMNS ... pin_hash` returns empty / table missing.

- [ ] **Step 3: Implement schema changes**

- `backend/schema.sql`: add `pin_hash VARCHAR(255) NULL` and `pin_set_at DATETIME NULL` to the `farmers` CREATE TABLE (after `credit_hold`); append the `login_attempts` and `schemes` CREATE TABLE blocks per Interfaces.
- `backend/src/Bootstrap.php` `migrate()`: after the schema execution, add (same idempotent style as existing ALTERs there):

```php
$pdo->exec('ALTER TABLE farmers ADD COLUMN IF NOT EXISTS pin_hash VARCHAR(255) NULL');
$pdo->exec('ALTER TABLE farmers ADD COLUMN IF NOT EXISTS pin_set_at DATETIME NULL');
```

(Tables are covered by `CREATE TABLE IF NOT EXISTS` in schema.sql on every migrate run.)

- [ ] **Step 4: Run to verify pass**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerPortalTest`
Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add backend/schema.sql backend/src/Bootstrap.php backend/tests/FarmerPortalTest.php
git commit -m "feat(retailer): schema for farmer PIN login (pin_hash, login_attempts, schemes)"
```

---

### Task 2: Farmer auth — token branch, login/logout, PIN creation, rate limit

**Files:**
- Modify: `backend/src/Auth.php` (`authenticate()` only)
- Create: `backend/src/Api/FarmerPortalController.php`
- Modify: `backend/src/Router.php` (`handleForTest()` public routes)
- Modify: `api.php` (set `kk_session` cookie on farmer login, same block as staff login)
- Test: `backend/tests/FarmerAuthTest.php` (new)

**Interfaces:**
- Consumes: `Auth::issueToken(string $shopId, string $userId, string $role = 'owner', ?string $secret = null): string` (unchanged), `Auth::verify()`, `Config::$appSecret`, `AppException`.
- Produces (relied on by Tasks 3, 5, 6):
  - `Auth::authenticate()` returns `ShopContext(shopId: farmer's shop_id, userId: farmer_id, role: 'farmer')` for tokens whose claim `role === 'farmer'` — looked up in `farmers` (401 `unauthenticated` if the farmer row no longer exists). Non-farmer claims keep the existing `users` lookup untouched.
  - `POST /v1/farmer/auth/login` body `{mobile: string, pin: string, pin_confirm?: string}` → 200 with the **same response shape as `AuthController::login`** (`token, shop_id, user_id, username, full_name, role, demo_mode, shop{...}` where `username = mobile`, `role = 'farmer'`), or errors:
    - `401 invalid_credentials` — unknown mobile, or wrong PIN
    - `422 invalid_pin` — `pin` fails `/^\d{4,6}$/`, or `pin_confirm` absent/mismatched while `pin_hash IS NULL` (first login)
    - `429 too_many_attempts` (`retryable: true`) — ≥5 failed attempts for same mobile+ip in last 15 minutes (checked before credential verification)
  - `POST /v1/farmer/auth/logout` → 200 (stateless token; mirrors staff logout)
  - Behavior: first login (`pin_hash IS NULL`) treats `pin` as the NEW PIN and requires matching `pin_confirm`; on success sets `pin_hash = password_hash($pin)`, `pin_set_at = NOW()`, deletes that mobile+ip's attempt rows, issues token. Normal login: `password_verify` against `pin_hash`; on success clears attempts. Multi-row mobiles (same mobile in several shops): verification tries each candidate until one verifies; PIN *creation* requires exactly one candidate (else `401 invalid_credentials`).

- [ ] **Step 1: Write the failing tests**

New `backend/tests/FarmerAuthTest.php` (setUp identical to `AuthTest`; helper `login(array $body): array` calling `Router::handleForTest('POST', '/v1/farmer/auth/login', ...)`):

```php
public function testFarmerTokenAuthenticatesAgainstFarmersTable(): void
{
    $res = $this->login(['mobile' => '9811122334', 'pin' => '1234', 'pin_confirm' => '1234']);
    $this->assertSame(200, $res['status']);
    $token = $res['body']['token'];
    $this->assertSame('farmer', $res['body']['role']);
    // authenticate() must accept it (users-table lookup would 401)
    $ctx = ShopContext::fromRequest($this->pdo, $this->config, ['authorization' => 'Bearer ' . $token]);
    $this->assertSame('farmer', $ctx->role);
    $this->assertSame('f_2', $ctx->userId); // seeded farmer, mobile 9811122334
}

public function testFirstLoginPinValidation(): void
{
    // f_3 (9822244556) has no PIN in seed → first-login path
    $bad = $this->login(['mobile' => '9822244556', 'pin' => 'abc', 'pin_confirm' => 'abc']);
    $this->assertSame(422, $bad['status']);
    $mismatch = $this->login(['mobile' => '9822244556', 'pin' => '1234', 'pin_confirm' => '9999']);
    $this->assertSame(422, $mismatch['status']);
    // pin_hash must still be NULL after both
    $stmt = $this->pdo->prepare("SELECT pin_hash FROM farmers WHERE farmer_id = 'f_3'");
    $stmt->execute();
    $this->assertNull($stmt->fetchColumn());
    // missing confirm entirely
    $noConfirm = $this->login(['mobile' => '9822244556', 'pin' => '1234']);
    $this->assertSame(422, $noConfirm['status']);
}

public function testFirstLoginSetsPinAndIssuesToken(): void
{
    $res = $this->login(['mobile' => '9822244556', 'pin' => '5678', 'pin_confirm' => '5678']);
    $this->assertSame(200, $res['status']);
    $this->assertSame('farmer', $res['body']['role']);
    // second login with just pin works now
    $again = $this->login(['mobile' => '9822244556', 'pin' => '5678']);
    $this->assertSame(200, $again['status']);
}

public function testUnknownMobileMatchesWrongPinResponse(): void
{
    $unknown = $this->login(['mobile' => '0000000000', 'pin' => '1234']);
    $wrong = $this->login(['mobile' => '9811122334', 'pin' => '0000']);
    $this->assertSame(401, $unknown['status']);
    $this->assertSame(401, $wrong['status']);
    $this->assertSame($unknown['body']['error']['code'], $wrong['body']['error']['code']);
    $this->assertSame($unknown['body']['error']['message'], $wrong['body']['error']['message']);
}

public function testRateLimitAfterFiveFailures(): void
{
    for ($i = 0; $i < 5; $i++) {
        $this->login(['mobile' => '9811122334', 'pin' => '9999']);
    }
    $blocked = $this->login(['mobile' => '9811122334', 'pin' => '9999']);
    $this->assertSame(429, $blocked['status']);
    $this->assertTrue($blocked['body']['error']['retryable'] === true);
    // even the CORRECT pin is blocked while limited
    $correct = $this->login(['mobile' => '9811122334', 'pin' => '1234']);
    $this->assertSame(429, $correct['status']);
}

public function testSuccessfulLoginClearsAttempts(): void
{
    for ($i = 0; $i < 4; $i++) {
        $this->login(['mobile' => '9811122334', 'pin' => '9999']);
    }
    $ok = $this->login(['mobile' => '9811122334', 'pin' => '1234']);
    $this->assertSame(200, $ok['status']);
    // attempts for this mobile+ip wiped
    $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE mobile = '9811122334'");
    $stmt->execute();
    $this->assertSame(0, (int) $stmt->fetchColumn());
    // and they start fresh: 4 more failures still allow login #6
    for ($i = 0; $i < 4; $i++) {
        $this->login(['mobile' => '9811122334', 'pin' => '9999']);
    }
    $this->assertSame(200, $this->login(['mobile' => '9811122334', 'pin' => '1234'])['status']);
}
```

Note: the rate-limit test assumes seeded farmer `9811122334` has PIN `1234` — that seed change lands in Task 4. **Write Tasks 2 and 4's seed change together if needed to keep tests green at each commit** (allowed: seed PIN is a one-line addition in `Bootstrap::seedDemo()` — add it here if `testFarmerTokenAuthenticatesAgainstFarmersTable` requires it; Task 4 adds only the schemes seed).

- [ ] **Step 2: Run to verify failure**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerAuthTest`
Expected: FAIL — route 404 (`Endpoint not found`).

- [ ] **Step 3: Implement**

- `backend/src/Auth.php` `authenticate()`: after decoding `$claims`, branch:

```php
if (($claims['role'] ?? '') === 'farmer') {
    // SELECT shop_id FROM farmers WHERE farmer_id = ? — 401 'unauthenticated' if missing
    return new ShopContext(shopId: ..., userId: $farmerId, role: 'farmer');
}
```

  Place it before the existing `users` lookup; do not alter the users path.
- `backend/src/Api/FarmerPortalController.php`: `login(PDO, Config, array $body): array` and `logout(): array` implementing the contract above. Get client IP via `$_SERVER['REMOTE_ADDR'] ?? ''`. Failed attempts: `INSERT INTO login_attempts (mobile, ip)`; limit check `SELECT COUNT(*) ... attempted_at > NOW() - INTERVAL 15 MINUTE` ≥ 5 → `AppException('too_many_attempts', ..., 429, retryable: true)` (check `AppException` constructor's retryable arg — mirror how other retryable errors construct it).
- `backend/src/Router.php` `handleForTest()`: add the farmer public routes next to the staff auth routes (before `ShopContext::fromRequest`):

```php
if ($method === 'POST' && $path === '/v1/farmer/auth/login') {
    return ['status' => 200, 'body' => FarmerPortalController::login($pdo, $config, $body)];
}
if ($method === 'POST' && $path === '/v1/farmer/auth/logout') {
    return ['status' => 200, 'body' => FarmerPortalController::logout()];
}
```

- `api.php`: extend the cookie-set condition to also match `/v1/farmer/auth/login` (same `setcookie` args).
- Seed PIN (see Step 1 note): in `Bootstrap::seedDemo()` farmer insert, add pin columns for `f_1`/`f_2` = `password_hash('1234')`, leave `f_3` NULL; make it idempotent (e.g. `UPDATE farmers SET pin_hash = ? WHERE farmer_id IN ('f_1','f_2') AND pin_hash IS NULL` after the insert loop).

- [ ] **Step 4: Run to verify pass**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerAuthTest`
Expected: PASS (6 tests)

- [ ] **Step 5: Run full backend suite (regression)**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit`
Expected: OK — all pre-existing tests still pass (the `authenticate()` branch must not disturb staff tokens).

- [ ] **Step 6: Commit**

```bash
git add backend/src/Auth.php backend/src/Api/FarmerPortalController.php backend/src/Router.php api.php backend/src/Bootstrap.php backend/tests/FarmerAuthTest.php
git commit -m "feat(retailer): farmer mobile+PIN login with first-login PIN creation and rate limit"
```

---

### Task 3: Role guard + farmer portal read endpoints

**Files:**
- Modify: `backend/src/Router.php` (`dispatch()` guard + 4 new route matches)
- Create: `backend/src/Api/FarmerPortalController.php` (extend: `me`, `dashboard`, `bills`, `schemes`)
- Test: extend `backend/tests/FarmerPortalTest.php`

**Interfaces:**
- Consumes: `ShopContext` with `role='farmer'`, `userId=farmer_id`, `shopId` (Task 2); `schemes` table (Task 1).
- Produces (relied on by Tasks 5–7):
  - **Guard** at the top of `Router::dispatch()` (after `normalizePath`):
    - `ctx.role === 'farmer'` and path does NOT start with `/v1/farmer/` → `AppException('forbidden', ..., 403)`
    - `ctx.role !== 'farmer'` and path DOES start with `/v1/farmer/` → `AppException('forbidden', ..., 403)`
    - (Public farmer auth routes never reach `dispatch` — they return in `handleForTest`.)
  - `GET /v1/farmer/me` → `{farmer: {farmer_id, name, mobile, village, crops, acreage, preferred_language, credit_limit, udhaar_balance, credit_hold}, shop: {shop_id, name, address}}`
  - `GET /v1/farmer/dashboard` → `{farmer: {name, udhaar_balance, credit_limit, credit_hold}, shop: {name}, recent_bills: [{bill_id, bill_no, created_at, total, udhaar_amount}]}` (recent_bills = active bills for session farmer, `ORDER BY created_at DESC LIMIT 3`)
  - `GET /v1/farmer/bills?limit=N` → `{items: [{bill_id, bill_no, created_at, total, udhaar_amount, status}]}` — `limit` default 20, cap 100; `WHERE shop_id = ctx.shopId AND farmer_id = ctx.userId AND status = 'active' ORDER BY created_at DESC`
  - `GET /v1/farmer/schemes` → `{items: [{scheme_id, title, scheme_type, value, scope_type, scope_id, starts_on, ends_on, audience}]}` — `WHERE audience = 'farmer' AND starts_on <= CURDATE() AND ends_on >= CURDATE()`
  - **Every query takes farmer_id/shop_id from `$ctx` only** — no farmer id accepted from query/body, ever.

- [ ] **Step 1: Write the failing tests**

Append to `backend/tests/FarmerPortalTest.php` (helpers: `farmerToken(): string` logs in as `9811122334`/`1234`; `asFarmer($path)` wraps `handleForTest` with the Bearer header; `asStaff($path)` uses an owner token from `POST /v1/auth/login` with `owner`/`secret`):

```php
public function testFarmerForbiddenFromRetailerRoutes(): void
{
    foreach (['/v1/products', '/v1/dashboard', '/v1/farmers', '/v1/reports'] as $path) {
        $res = $this->asFarmer('GET', $path);
        $this->assertSame(403, $res['status'], $path);
        $this->assertSame('forbidden', $res['body']['error']['code']);
    }
}

public function testStaffForbiddenFromFarmerRoutes(): void
{
    foreach (['/v1/farmer/me', '/v1/farmer/dashboard', '/v1/farmer/bills', '/v1/farmer/schemes'] as $path) {
        $res = $this->asStaff('GET', $path);
        $this->assertSame(403, $res['status'], $path);
    }
}

public function testBillsScopedToSessionFarmer(): void
{
    // seed bills for f_1 and f_2 exist? If not, insert one bill row per farmer directly via SQL in the test.
    $res = $this->asFarmer('GET', '/v1/farmer/bills');
    $this->assertSame(200, $res['status']);
    foreach ($res['body']['items'] as $bill) {
        $stmt = $this->pdo->prepare('SELECT farmer_id FROM bills WHERE bill_id = ?');
        $stmt->execute([$bill['bill_id']]);
        $this->assertSame('f_2', $stmt->fetchColumn()); // session farmer only — never f_1/f_3
    }
    // tampering with params must not widen scope
    $tampered = $this->asFarmer('GET', '/v1/farmer/bills?farmer_id=f_1&limit=100');
    foreach ($tampered['body']['items'] as $bill) {
        $stmt = $this->pdo->prepare('SELECT farmer_id FROM bills WHERE bill_id = ?');
        $stmt->execute([$bill['bill_id']]);
        $this->assertSame('f_2', $stmt->fetchColumn());
    }
}

public function testDashboardMatchesSessionFarmer(): void
{
    $res = $this->asFarmer('GET', '/v1/farmer/dashboard');
    $this->assertSame(200, $res['status']);
    $stmt = $this->pdo->prepare("SELECT udhaar_balance, credit_limit, credit_hold FROM farmers WHERE farmer_id = 'f_2'");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $this->assertSame((float) $row['udhaar_balance'], (float) $res['body']['farmer']['udhaar_balance']);
    $this->assertSame((float) $row['credit_limit'], (float) $res['body']['farmer']['credit_limit']);
    $this->assertSame((bool) $row['credit_hold'], (bool) $res['body']['farmer']['credit_hold']);
    $this->assertLessThanOrEqual(3, count($res['body']['recent_bills']));
}

public function testMeReturnsProfileAndShop(): void
{
    $res = $this->asFarmer('GET', '/v1/farmer/me');
    $this->assertSame(200, $res['status']);
    $this->assertSame('Sita Devi', $res['body']['farmer']['name']);
    $this->assertNotEmpty($res['body']['shop']['name']);
}

public function testSchemesExcludeExpired(): void
{
    // direct SQL: one active farmer scheme, one expired farmer scheme, one active shop scheme
    $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_active','Active Farmer Offer','brand','b1','discount',10,CURDATE()-1,CURDATE()+10,1,'farmer')");
    $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_expired','Expired','brand','b1','discount',10,CURDATE()-30,CURDATE()-1,1,'farmer')");
    $this->pdo->exec("INSERT IGNORE INTO schemes VALUES ('sch_t_shop','Shop Only','brand','b1','discount',10,CURDATE()-1,CURDATE()+10,1,'shop')");
    $res = $this->asFarmer('GET', '/v1/farmer/schemes');
    $this->assertSame(200, $res['status']);
    $ids = array_column($res['body']['items'], 'scheme_id');
    $this->assertContains('sch_t_active', $ids);
    $this->assertNotContains('sch_t_expired', $ids);
    $this->assertNotContains('sch_t_shop', $ids);
}
```

(If no seeded bills exist for f_2, insert minimal bill rows with `INSERT IGNORE` in `testBillsScopedToSessionFarmer` — `bill_id, shop_id, bill_no, farmer_id, total` suffice.)

- [ ] **Step 2: Run to verify failure**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerPortalTest`
Expected: FAIL — farmer gets 404/200 on retailer routes (no guard yet), endpoints `not_found`.

- [ ] **Step 3: Implement**

- `Router::dispatch()`: role guard immediately after `$cfg = ...` line (skip guard for nothing — apply unconditionally; public auth routes never reach here).
- `FarmerPortalController`: add `me`, `dashboard`, `bills`, `schemes` static methods taking `(PDO $pdo, ShopContext $ctx, array $query)`. All SQL per Interfaces; prepared statements everywhere; `limit` clamped `max(1, min(100, (int)($query['limit'] ?? 20)))`.
- Wire 4 `GET` matches in `dispatch()` under the `/v1/farmer/` prefix.

- [ ] **Step 4: Run to verify pass**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter FarmerPortalTest`
Expected: PASS (all tests in file, including Task 1's two).

- [ ] **Step 5: Full suite + commit**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit`
Expected: OK (all suites).

```bash
git add backend/src/Router.php backend/src/Api/FarmerPortalController.php backend/tests/FarmerPortalTest.php
git commit -m "feat(retailer): farmer portal endpoints with strict role guard and session scoping"
```

---

### Task 4: Seed farmer schemes

**Files:**
- Modify: `backend/src/Bootstrap.php` (`seedDemo()` — new `seedFarmerSchemes()` helper called from `seedDemo`)
- Test: extend `backend/tests/SeedFarmerSchemesTest.php` or add to `FarmerPortalTest.php`

**Interfaces:**
- Consumes: `schemes` table (Task 1), `CURDATE()`-relative dating decision (Review Focus #6).
- Produces: ≥2 active `audience='farmer'` schemes + ≥1 `audience='shop'` scheme, idempotent (`INSERT IGNORE`, fixed `scheme_id`s: `sch_f_1`, `sch_f_2`, `sch_s_1`), windows `starts_on = CURDATE() - 1`, `ends_on = CURDATE() + 30`. Example titles: `Kisan Combo — 10% off Urea + Pesticide` (farmer), `MRP Cashback ₹20 on 5 kg` (farmer), `Bulk Slab — ₹5/bag off on 50+ bags` (shop).

- [ ] **Step 1: Write the failing test**

```php
public function testSeedCreatesActiveFarmerSchemes(): void
{
    $stmt = $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'farmer' AND starts_on <= CURDATE() AND ends_on >= CURDATE()");
    $this->assertGreaterThanOrEqual(2, (int) $stmt->fetchColumn());
    $shop = $this->pdo->query("SELECT COUNT(*) FROM schemes WHERE audience = 'shop'")->fetchColumn();
    $this->assertGreaterThanOrEqual(1, (int) $shop);
    // idempotent: re-seed adds nothing
    $before = (int) $this->pdo->query('SELECT COUNT(*) FROM schemes')->fetchColumn();
    Bootstrap::seedDemo($this->pdo);
    $after = (int) $this->pdo->query('SELECT COUNT(*) FROM schemes')->fetchColumn();
    $this->assertSame($before, $after);
}
```

- [ ] **Step 2: Run to verify failure**

Run: `podman exec krushikendra_php_1 backend/vendor/bin/phpunit --filter testSeedCreatesActiveFarmerSchemes`
Expected: FAIL (count 0).

- [ ] **Step 3: Implement** — `Bootstrap::seedFarmerSchemes(PDO): void` with the three `INSERT IGNORE` rows per Interfaces; call it from `seedDemo()` next to the other seed helpers. No `mt_srand` involvement (fixed values), so determinism is untouched.

- [ ] **Step 4: Run to verify pass** — same filter → PASS; then full suite → OK.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Bootstrap.php backend/tests/
git commit -m "feat(retailer): seed farmer-facing demo schemes with live date windows"
```

---

### Task 5: Frontend — login screen mode switch (Shop staff | Farmer)

**Files:**
- Modify: `frontend/src/pages/LoginPage.tsx`
- Modify: `frontend/src/i18n/en.ts`, `frontend/src/i18n/hi.ts` (identical new key set)
- Test: extend `frontend/src/__tests__/login.test.tsx`

**Interfaces:**
- Consumes: `POST /v1/farmer/auth/login` contract (Task 2); existing `apiFetch`, `saveSession`, `AuthSession` (reuse as-is — farmer response matches its shape with `role: 'farmer'`).
- Produces (relied on by Task 6): `LoginPage` renders a segmented control (two buttons, `aria-pressed`, default **Shop staff** — same pattern as the central catalog switch); farmer mode shows Mobile + PIN inputs and, on first-login 422 `invalid_pin`, reveals a `Confirm PIN` field and resubmits; on 200 calls `saveSession(session)` + `onLoginSuccess(session)` exactly as staff login does. New i18n keys (both files): `login.modeStaff`, `login.modeFarmer`, `login.mobile`, `login.pin`, `login.pinConfirm`, `login.firstPinHint`.

- [ ] **Step 1: Write the failing tests** (in `frontend/src/__tests__/login.test.tsx`, following its existing render/`userEvent` patterns)

```tsx
test('farmer mode logs in via farmer endpoint', async () => {
  // render LoginPage; click "Farmer" mode button;
  // type mobile 9811122334, pin 1234; submit;
  // assert fetch called with /v1/farmer/auth/login and onLoginSuccess called with role 'farmer'
});
test('first-login 422 invalid_pin reveals confirm field', async () => {
  // submit farmer login → mock 422 {error:{code:'invalid_pin'}};
  // assert Confirm PIN input appears; fill matching confirm; resubmit → mock 200 → success
});
test('staff mode is default', () => {
  // render; assert username input present and farmer mobile input absent
});
```

- [ ] **Step 2: Run to verify failure** — `cd frontend && npm test -- --run login` → FAIL.

- [ ] **Step 3: Implement** — mode state (`'staff' | 'farmer'`), segmented buttons above the existing form, farmer form branch submitting `{mobile, pin, pin_confirm?}`; catch `ApiError` with `code === 'invalid_pin'` to reveal confirm. Keep the existing staff path byte-for-byte behavior. Style: existing `kk-btn` / `kk-seg`-style classes only (grep `styles.css` for the central-style pill if present; otherwise reuse `kk-btn` with `aria-pressed`). No token edits.

- [ ] **Step 4: Run to verify pass** — `cd frontend && npm test -- --run` → all pass (existing `login.test.tsx` staff tests included).

- [ ] **Step 5: i18n parity + commit**

Run: `cd frontend && npm test -- --run i18n` (existing parity test must pass).

```bash
git add frontend/src/pages/LoginPage.tsx frontend/src/i18n/en.ts frontend/src/i18n/hi.ts frontend/src/__tests__/login.test.tsx
git commit -m "feat(retailer): farmer login mode on login screen (mobile + PIN)"
```

---

### Task 6: Frontend — farmer portal screens + role branch

**Files:**
- Create: `frontend/src/farmer/FarmerApp.tsx` (shell + nav + logout)
- Create: `frontend/src/farmer/FarmerDashboardPage.tsx`
- Create: `frontend/src/farmer/FarmerBillsPage.tsx`
- Create: `frontend/src/farmer/FarmerSchemesPage.tsx`
- Create: `frontend/src/farmer/FarmerProfilePage.tsx`
- Modify: `frontend/src/App.tsx` (role branch before `Layout`)
- Modify: `frontend/src/i18n/en.ts`, `frontend/src/i18n/hi.ts`
- Test: `frontend/src/__tests__/farmer.test.tsx` (new)

**Interfaces:**
- Consumes: endpoints from Task 3; `AuthSession.role` (existing field); `useI18n()`; `apiFetch`.
- Produces: `FarmerApp({session, onLogout})` — if `session.role !== 'farmer'` renders nothing (defensive). Internal `activeScreen` state with nav: **Dashboard | My Bills | Schemes | Profile**. App.tsx branch:

```tsx
if (session?.role === 'farmer') {
  return <I18nProvider><FarmerApp session={session} onLogout={() => void handleLogout()} /></I18nProvider>;
}
```

  placed before the existing `ProtectedRoute`/`Layout` render (farmer session still requires `session.token`, so gate on `session && session.role === 'farmer'`; no session → existing `LoginPage` fallback as today).
  Screens fetch on mount via `apiFetch('/v1/farmer/...')`; dashboard shows `udhaar_balance` prominently, a hold banner when `credit_hold` is truthy, credit-limit usage bar (`balance/limit`), last 3 bills; bills list; schemes list (title, value, `starts_on–ends_on`); profile (name, village, crops, language, shop name + address) and a Logout button calling `onLogout`. New i18n keys (both files): `farmer.navDashboard`, `farmer.navBills`, `farmer.navSchemes`, `farmer.navProfile`, `farmer.balance`, `farmer.creditLimit`, `farmer.holdBanner`, `farmer.noBills`, `farmer.noSchemes`, `farmer.logout`, `farmer.owed` (or equivalent set — keep ≤12 keys).

- [ ] **Step 1: Write the failing tests** (`frontend/src/__tests__/farmer.test.tsx`)

```tsx
test('farmer session renders portal, not retailer shell', () => {
  // session with role 'farmer'; render App (or FarmerApp under App);
  // assert nav shows Dashboard/My Bills/Schemes/Profile;
  // assert NO retailer nav markers (POS, Inventory, Reports texts absent)
});
test('dashboard renders balance, hold banner, recent bills', async () => {
  // mock GET /v1/farmer/dashboard → {farmer:{udhaar_balance:2400, credit_limit:5000, credit_hold:0, name:'Sita Devi'}, shop:{name:'...'}, recent_bills:[{bill_id:'b1', bill_no:'INV-1', created_at:'...', total:500, udhaar_amount:200}]};
  // assert 2,400 rendered, bill INV-1 rendered
});
test('hold banner shows when credit_hold is 1', async () => { /* mock credit_hold:1 → assert holdBanner text */ });
test('bills and schemes screens fetch their endpoints', async () => {
  // mock /v1/farmer/bills → {items:[...]}; /v1/farmer/schemes → {items:[{scheme_id:'sch_f_1', title:'Kisan Combo', value:10, starts_on:'...', ends_on:'...'}]};
  // navigate to each nav item; assert fetch URLs and rendered titles
});
test('profile shows farmer and shop info with logout', async () => { /* mock /v1/farmer/me; click logout → onLogout called */ });
```

- [ ] **Step 2: Run to verify failure** — `cd frontend && npm test -- --run farmer` → FAIL (module not found).

- [ ] **Step 3: Implement** — the five files + App.tsx branch per Interfaces. All screens use `kk-card`/`kk-stack`/`kk-btn` classes and tokens only. No `setInterval`, no new deps, loading + empty states per screen (`farmer.noBills` / `farmer.noSchemes`).

- [ ] **Step 4: Run to verify pass** — `cd frontend && npm test -- --run` → all green.

- [ ] **Step 5: Build + i18n + tokens + commit**

Run: `cd frontend && npm run build` (tsc clean); `npm test -- --run i18n`; `diff docs/design/ui-tokens.css frontend/src/styles/tokens.css` (empty).

```bash
git add frontend/src/farmer frontend/src/App.tsx frontend/src/i18n frontend/src/__tests__/farmer.test.tsx
git commit -m "feat(retailer): farmer portal screens (dashboard, bills, schemes, profile)"
```

---

### Task 7: Playwright E2E + full verification

**Files:**
- Create: `frontend/e2e/farmer.spec.ts`
- Modify: none otherwise (fix only genuine bugs found, minimally)

**Interfaces:**
- Consumes: everything above; E2E infra (Vite dev 5173 proxying 8080, `playwright.config.ts` unchanged).
- Produces: one happy-path spec + green everything.

- [ ] **Step 1: Write the failing E2E spec**

`frontend/e2e/farmer.spec.ts` (mirror `billing.spec.ts` structure/selectors — use `getByRole`/test ids consistent with the app):

```ts
test('farmer logs in, sees dashboard, bills, schemes, logs out', async ({ page }) => {
  await page.goto('/');
  await page.getByRole('button', { name: 'Farmer' }).click();
  await page.getByLabel(/mobile/i).fill('9811122334');
  await page.getByLabel(/pin/i).fill('1234');
  await page.getByRole('button', { name: /sign in|login/i }).click();
  await expect(page.getByText(/2,400|2400/).first()).toBeVisible(); // seeded balance
  await page.getByRole('button', { name: /my bills/i }).click();
  await page.getByRole('button', { name: /schemes/i }).click();
  await expect(page.getByText(/kisan combo/i).first()).toBeVisible();
  await page.getByRole('button', { name: /logout/i }).click();
  await expect(page.getByText(/welcome back|shop login/i).first()).toBeVisible();
});
```

(Adjust labels/text to the actual i18n strings once Task 5/6 land — the assertions' *intent* is fixed: login → balance visible → bills → schemes → logout.)

- [ ] **Step 2: Run to verify failure** — `cd frontend && npx playwright test farmer` → FAIL (no farmer UI yet / selector missing).

- [ ] **Step 3: Fix implementation bugs only** if the spec exposes one (minimal diff, reported explicitly). Never weaken the spec to pass.

- [ ] **Step 4: Full verification battery** — all must pass:

```bash
podman exec krushikendra_php_1 backend/vendor/bin/phpunit          # OK (all suites)
cd frontend && npm test -- --run                                    # all pass
cd frontend && npm run build                                        # tsc + vite clean
cd frontend && npx playwright test                                  # old 4 + new farmer spec pass
diff docs/design/ui-tokens.css frontend/src/styles/tokens.css       # empty
git show --stat HEAD | grep -c 'central/'                           # 0 (central untouched)
```

- [ ] **Step 5: Live smoke (real HTTP, proves served build)**

```bash
TOKEN=$(curl -s -X POST http://localhost:8080/v1/farmer/auth/login -H 'Content-Type: application/json' -d '{"mobile":"9811122334","pin":"1234"}' | sed 's/.*"token":"\([^"]*\)".*/\1/')
curl -s http://localhost:8080/v1/farmer/dashboard -H "Authorization: Bearer $TOKEN"   # JSON with Sita Devi balance
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/v1/products -H "Authorization: Bearer $TOKEN"  # 403
```

- [ ] **Step 6: Document demo credentials + Commit**

Add the farmer login row to the credentials table in `HANDOFF.md`:
`Retailer farmer portal (8080) | mobile 9811122334 (Sita Devi) | PIN 1234 — first login for9822244556 creates a PIN`.

```bash
git add frontend/e2e/farmer.spec.ts HANDOFF.md
git commit -m "test(retailer): E2E farmer login happy path; document demo farmer credentials"
```

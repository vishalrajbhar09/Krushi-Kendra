# Antigravity Prompt — Farmer Login (Farmer Portal)

Copy the block below into Antigravity as your next prompt. It implements the
approved plan task-by-task (7 tasks, TDD, one commit per task).

## Prompt (copy-paste)

```text
Implement the Farmer Login feature (farmer portal inside the retailer app),
strictly following the approved plan. TDD throughout: write each failing
test first, confirm it fails, implement, confirm it passes, commit.

FIRST, read these files completely — they are the source of truth:
1. docs/superpowers/plans/2026-12-24-farmer-login.md (THE PLAN — implement
   it task by task, all 7 tasks, all steps, in order)
2. docs/superpowers/specs/2026-12-24-farmer-login-design.md (the design)
3. backend/schema.sql, backend/src/Bootstrap.php (migrate + seedDemo)
4. backend/src/Auth.php, backend/src/ShopContext.php, backend/src/Router.php
   (handleForTest public routes + dispatch), backend/src/Api/AuthController.php
5. backend/tests/AuthTest.php (test harness pattern to copy)
6. frontend/src/pages/LoginPage.tsx, frontend/src/App.tsx,
   frontend/src/api/client.ts, frontend/src/__tests__/login.test.tsx
7. docs/design/ui-tokens.css (tokens only — do NOT edit)

HARD RULES (violating any = task rejected):
- Retailer app only: change NOTHING under central/ (verify: git show --stat
  <commit> | grep central/ must be empty for every commit).
- No new npm or Composer dependencies.
- docs/design/ui-tokens.css must stay byte-identical to
  frontend/src/styles/tokens.css (diff must be empty at the end).
- No polling / setInterval anywhere.
- Failed farmer login is ALWAYS 401 invalid_credentials with an identical
  body for unknown-mobile vs wrong-PIN (no enumeration).
- PIN format 4-6 digits /^\d{4,6}$/; first login (pin_hash IS NULL) requires
  matching pin_confirm and sets the hash only on success.
- Rate limit: >=5 failed attempts per mobile+ip in 15 min -> 429
  retryable=true, checked BEFORE credential verification; success clears
  that mobile+ip's rows.
- Every farmer query takes shop_id/farmer_id from the session ShopContext
  ONLY — never from request query/body. Guard once in Router::dispatch():
  farmer token on non-/v1/farmer/* -> 403 forbidden; non-farmer token on
  /v1/farmer/* -> 403 forbidden.
- Auth::authenticate() gains a role==='farmer' branch that looks the
  farmer_id up in the farmers table (401 if gone); the existing users-table
  path must remain byte-for-byte unchanged. Auth::issueToken signature
  unchanged. ShopContext class unchanged (userId carries farmer_id).
- POST /v1/farmer/auth/login returns the SAME response shape as
  AuthController::login (token, shop_id, user_id, username=mobile,
  full_name, role='farmer', demo_mode, shop{...}); it is a public route in
  handleForTest, and api.php sets the kk_session cookie for it exactly like
  the staff login.
- Schemes are a NEW local retailers schemes table (they only exist in
  central today): mirror central's schema INCLUDING audience
  ENUM('shop','farmer') DEFAULT 'shop'. Seeded schemes use CURDATE()-relative
  windows (starts_on = CURDATE()-1, ends_on = CURDATE()+30), fixed ids
  sch_f_1, sch_f_2 (farmer), sch_s_1 (shop), INSERT IGNORE idempotent,
  titles per the plan. No mt_srand involvement.
- Seeded PINs: f_1 (9876543210) and f_2 (9811122334) get password_hash('1234')
  via an idempotent UPDATE ... WHERE pin_hash IS NULL; f_3 (9822244556) stays
  NULL to demo first-login PIN creation.
- All new UI strings go through BOTH frontend/src/i18n/en.ts and hi.ts with
  the identical key set (the existing i18n parity test must pass).
- Login screen: segmented control (two buttons, aria-pressed, default
  "Shop staff") — NOT a dropdown; farmer mode = Mobile + PIN; on 422
  invalid_pin reveal a Confirm PIN field and resubmit.
- App.tsx branches to <FarmerApp> when session.role === 'farmer' BEFORE the
  retailer Layout mounts; FarmerApp renders only: Dashboard, My Bills,
  Schemes, Profile + logout. Dashboard: udhaar_balance prominent, hold
  banner when credit_hold, credit-limit usage, last 3 bills (LIMIT 3).
- Never weaken, skip, or delete a test to make things pass. Never fix a
  failure by changing an assertion's meaning.

TASK ORDER (each ends with a green suite + its own commit, per the plan):
1. Schema: farmers.pin_hash/pin_set_at, login_attempts table, schemes
   table; idempotent ALTERs in Bootstrap::migrate() (ADD COLUMN IF NOT
   EXISTS, MariaDB 11.4). Tests: migration runs 3x safely, tables exist.
2. Farmer auth: authenticate() farmer branch, FarmerPortalController
   (login/logout), public routes in handleForTest, kk_session cookie in
   api.php, seed PINs, rate limit. Tests: 6 named tests in
   backend/tests/FarmerAuthTest.php (plan has the exact code). Then FULL
   backend suite must still pass (staff tokens unaffected).
3. Role guard + GET /v1/farmer/me, /dashboard, /bills?limit= (default 20,
   cap 100), /schemes (audience='farmer', starts_on<=CURDATE()<=ends_on).
   Tests: the 6 named tests in FarmerPortalTest (403 both directions,
   cross-farmer scoping incl. tampered ?farmer_id=f_1, dashboard matches
   row, expired/shop schemes excluded).
4. Seed farmer schemes (>=2 active farmer, >=1 shop, idempotent re-seed).
5. Login screen mode switch + i18n keys + 3 Vitest tests (extend
   login.test.tsx per plan).
6. frontend/src/farmer/ (FarmerApp + 4 screen files) + App.tsx branch +
   i18n keys + frontend/src/__tests__/farmer.test.tsx (5 tests per plan).
7. frontend/e2e/farmer.spec.ts (login -> balance -> bills -> schemes ->
   logout), fix ONLY genuine implementation bugs found by it (minimal diff,
   reported), add farmer credentials row to HANDOFF.md, then run the full
   verification battery.

VERIFICATION BATTERY (run ALL at the end; paste real output for each):
  podman exec krushikendra_php_1 backend/vendor/bin/phpunit
    -> OK (all suites; was 48 tests before this feature)
  cd frontend && npm test -- --run
    -> all pass (existing + new)
  cd frontend && npm run build
    -> tsc + vite clean
  cd frontend && npx playwright test
    -> previous 4 + new farmer spec pass (stack must be up; if down:
       podman-compose up -d)
  diff docs/design/ui-tokens.css frontend/src/styles/tokens.css
    -> empty
  git log --oneline -> 7 new commits, one per task, all messages matching
    the plan; git status --short -> clean (no stray files)
  git show --stat <each new commit> | grep central/ -> no matches
  Live smoke:
    TOKEN=$(curl -s -X POST http://localhost:8080/v1/farmer/auth/login
      -H 'Content-Type: application/json'
      -d '{"mobile":"9811122334","pin":"1234"}' | sed 's/.*"token":"\([^"]*\)".*/\1/')
    curl -s http://localhost:8080/v1/farmer/dashboard -H "Authorization: Bearer $TOKEN"
      -> JSON, Sita Devi, balance 2400
    curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/v1/products
      -H "Authorization: Bearer $TOKEN"
      -> 403

If a step's test fails after implementing it correctly per the plan, STOP
and report the exact failing test + output rather than improvising a
different design. Report at the end: table of Task | Files | Commit hash |
Test result, plus the full battery output. Do not start any other task,
do not touch central/, do not refactor existing code.
```

## What this pins (so nothing drifts)

| Concern | Pin |
|---|---|
| Source of truth | Plan + spec read first; 7 tasks in order, one commit each |
| Isolation | `central/` untouched (checked per commit); role guard once in `dispatch()` |
| Auth contract | `authenticate()` farmer branch, unchanged `issueToken`/`ShopContext`; login response mirrors staff shape; uniform 401 (no enumeration) |
| Rate limit | ≥5/15min → 422→429 retryable before verification; cleared on success |
| Scoping | ids from session only — tampered `?farmer_id=` proven useless by test |
| Schemes gap | New local `schemes` table (central-only today), `CURDATE()` windows so demo never shows empty |
| Seeded demo | f_1/f_2 PIN `1234`, f_3 first-login; documented in `HANDOFF.md` |
| Frontend | Segmented control (not dropdown), role branch before `Layout`, EN/HI key parity |
| Anti-patterns | No polling, no new deps, tokens untouched, tests never weakened, no improvisation — stop and report instead |
| Proof | Full battery with real output + live curl smoke incl. the 403 check |

# Design — Farmer Login (Farmer Portal in the Retailer App)

**Date:** 2026-12-24 · **Status:** awaiting approval
**Scope:** Retailer app only (`backend/` + `frontend/`, port 8080). Central untouched.

## Goal

Farmers get their own login to the retailer app and see only their own data:
their udhaar balance, their bills, farmer-facing schemes, and their profile.
The shop owner's world stays fully private.

## Decisions (approved in brainstorming)

- **Option 1** — portal lives inside the retailer app; no new app, no central involvement.
- **Auth: mobile number + PIN** (no SMS gateway exists, so no OTP).
- **Core job: D** — dashboard (balance), bills, schemes, profile.
- **Strict scoping** — farmer sessions read only their own rows; retailer-only
  endpoints reject farmer sessions with 403 and vice versa.

## 1. Data model (retailer `backend/schema.sql`)

Add to `farmers`:

```sql
pin_hash VARCHAR(255) NULL,          -- NULL = PIN not yet set
pin_set_at DATETIME NULL
```

- PIN: 4–6 digits, stored with `password_hash()` (bcrypt/argon, same as users).
- Idempotent `ALTER TABLE ... ADD COLUMN IF NOT EXISTS` in `Bootstrap::migrate()`
  (same pattern as the central `audience` migration — the dev DB already has the table).
- No separate sessions table: reuse the existing signed-token mechanism.

## 2. Auth flow

1. **First login (PIN creation):** farmer enters mobile → API finds the farmer
   scoped to the active shop session → `pin_hash IS NULL` → farmer creates a
   PIN (confirmed twice) → `pin_hash` set → token issued.
2. **Normal login:** mobile + PIN → `password_verify` against `pin_hash` →
   token issued.
3. **Wrong mobile / no PIN / bad PIN / credit-hold?** → uniform
   `401 invalid_credentials` (no enumeration of which farmers exist).
   Rate-limit style guard: after N failed attempts per mobile+IP, `429` with
   `retryable: true` (mirrors the existing error envelope; no daemon/cron —
   attempt counter lives in a tiny table or APCu-free signed cookie, decided
   in the plan; simplest is a `login_attempts` table with timestamp decay).
4. **Token:** same `Auth::issueToken()` shape, with
   `role = 'farmer'`, plus `farmer_id` in the payload. Expiry matches the
   existing shop-session token.

### Routes (new, all under `/v1/farmer/*`)

| Route | Purpose |
|---|---|
| `POST /v1/farmer/auth/login` | mobile + PIN (creates PIN on first use) |
| `POST /v1/farmer/auth/logout` | invalidate session |
| `GET /v1/farmer/me` | profile: name, village, crops, language, shop name |
| `GET /v1/farmer/dashboard` | `udhaar_balance`, `credit_limit`, `credit_hold`, recent bills summary |
| `GET /v1/farmer/bills` | that farmer's bills only (paginated) |
| `GET /v1/farmer/schemes` | schemes with `audience = 'farmer'` active today |

### Authorization rules (hard)

- Every `/v1/farmer/*` query filters by `farmer_id` taken **from the session
  token**, never from request input.
- Every existing retailer route (`/v1/pos`, `/v1/inventory`, `/v1/bills` (write),
  `/v1/reports`, `/v1/farmers` (list), …) returns `403 forbidden` when the token
  role is `farmer`.
- `/v1/farmer/*` returns `403` for `owner`/`staff` tokens.
- Implemented once in the router/middleware (role guard), not per-controller.

## 3. Frontend (retailer `frontend/`)

- **Login screen branch:** the existing `LoginPage` gains a mode switch
  *"Shop staff | Farmer"*. Farmer mode: mobile input → PIN input (or create-PIN
  step with confirm field). Same tokens, same session storage.
- **Routing:** the app uses `activeScreen` state (no react-router). If
  `session.role === 'farmer'`, render a dedicated `FarmerApp` screen set instead
  of `Layout`/retailer screens:
  - **Dashboard** — udhaar balance (large), credit limit + used %, hold banner
    if `credit_hold`, last 3 bills
  - **My Bills** — list with date, items count, amount, paid/due
  - **Schemes** — farmer-audience schemes (title, value, window)
  - **Profile** — name, village, crops, language, shop name, logout
- Retailer screens are not reachable in the router for farmer sessions
  (same isolation as the backend).
- **EN/HI:** all new strings go through the existing i18n keys;
  farmer's `preferred_language` seeds the default.
- Styling: existing `kk-*` classes and `ui-tokens.css` only — no new tokens,
  no new dependencies.

## 4. Demo/seed

`Bootstrap::seedDemo()` gives at least one seeded farmer a known PIN
(`1234` for demo purposes, documented in the handoff table) so the portal is
two clicks to demo. Determinism (`mt_srand`) and idempotency preserved.

## 5. Sync impact

- `farmer_login` activity is **local-only** — nothing new goes to central
  (central has no farmer-login concept; demo-only, no polling).
- No changes to the outbox contract or `Ingest.php`.

## 6. Tests (TDD order, written first)

1. **PHPUnit** `FarmerAuthTest`: first-login PIN creation; correct PIN → 200 +
   token with `role=farmer`; wrong PIN/mobile → 401; owner routes → 403 for
   farmer token; `/v1/farmer/*` → 403 for owner token; farmer A cannot read
   farmer B's bills (scoping).
2. **PHPUnit** `FarmerPortalTest`: dashboard numbers match the farmer's row;
   bills list contains only that farmer's bills; schemes endpoint returns only
   `audience='farmer'` active schemes.
3. **Migration test:** `migrate()` adds `pin_hash` to an existing table
   (idempotent, runs twice safely).
4. **Vitest** (`frontend/src/__tests__/`): login screen mode switch; farmer
   session renders farmer screens and no retailer nav; dashboard/bills/schemes
   render mocked payloads; EN/HI key coverage for new strings.
5. **Playwright:** one happy-path E2E — log in as seeded farmer, see balance,
   open bills, logout. Existing 4 tests must stay green.

## 7. Non-goals

- No OTP/SMS/WhatsApp sending (consent flag stays as-is, untouched).
- No central-side farmer login, no new container, no new tables beyond the two
  columns (+ optional `login_attempts`).
- No repayment recording (farmer views balance; shop records payments as today).
- No changes to `docs/design/ui-tokens.css` or the central app.

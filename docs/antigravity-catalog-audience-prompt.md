# Antigravity Prompt — Catalog Audience Switch (Shops | Farmers)

Copy the block below into Antigravity as your next prompt. It's one small feature, done TDD-style in a single pass.

## Prompt (copy-paste)

```text
Add an audience switch (Shops | Farmers) to the SKU Catalog section of the
central ERP's Catalog page.

FIRST, read these files completely before writing any code:
1. central/frontend/src/pages/CatalogPage.tsx (the section being changed —
   the "SKU Catalog" section.kk-card and the separate "Promotional Schemes"
   section.kk-card below it)
2. central/schema.sql (schemes table, lines ~75-86)
3. central/src/Domain/Catalog.php and central/src/Api/CatalogController.php
   (current listSchemes + route wiring)
4. central/src/Bootstrap.php (seedDemo — deterministic seeder)
5. central/tests/CatalogTest.php and central/tests/SeedTest.php
6. docs/design/ui-tokens.css (tokens only — do NOT edit; copy nothing)

Then implement this design (already approved — do not redesign):

APPROVED DESIGN — Option A:
- The "SKU Catalog" card header gets a segmented control (two buttons, NOT a
  dropdown): "Shops" | "Farmers". Default selection: Shops. Style with the
  existing pill/segment patterns in central/frontend/src/styles.css; use
  aria-pressed on the buttons; no new dependencies.
- The products table stays EXACTLY as it is: all SKUs, all brands including
  competitor rows (competitor neutrality is a hard rule — do not filter the
  product list by audience, ever).
- Directly below the products table, inside the same card, an audience-aware
  schemes strip: heading "Schemes for shops" / "Schemes for farmers", then a
  compact list of that audience's active schemes (title, scheme_type, value,
  starts_on–ends_on window). Switching the tab refetches on demand — NO
  polling, NO setInterval anywhere.
- Data model: schemes gains an audience dimension.
  * central/schema.sql: add `audience ENUM('shop','farmer') NOT NULL
    DEFAULT 'shop'` to the CREATE TABLE for schemes.
  * central/src/Bootstrap.php migrate(): existing dev databases already have
    the schemes table, so CREATE TABLE IF NOT EXISTS will not add the column.
    Run an idempotent `ALTER TABLE schemes ADD COLUMN IF NOT EXISTS audience
    ENUM('shop','farmer') NOT NULL DEFAULT 'shop'` (MariaDB 11.4 supports
    ADD COLUMN IF NOT EXISTS) on every migrate() — same pattern as all other
    DDL there.
- Backend contract (pin exactly):
  * Catalog::listSchemes(PDO $pdo, ?string $audience = null): array —
    when $audience is given, WHERE audience = ? ; every returned row includes
    its 'audience' field. Invalid audience value (not shop/farmer) -> throw
    AppException('invalid_audience', ..., 422).
  * Route: GET /v1/catalog/schemes?audience=shop|farmer — audience is an
    OPTIONAL query param; omitting it returns all schemes (backward
    compatible: the existing Promotional Schemes card keeps working with no
    param).
- The separate "Promotional Schemes" card below stays, unchanged in
  behavior, but each row gains a small audience pill (shop/farmer). Adding
  that pill is the ONLY change to that card — do not remove it, do not move
  it.
- Seeder (central/src/Bootstrap.php seedDemo): the deterministic generator
  must produce at least 2 schemes with audience='shop' and at least 2 with
  audience='farmer' (existing seeded schemes can be reassigned; farmer
  examples: "Kisan Combo — 10% off Urea + Pesticide", "MRP Cashback ₹20 on
  5 kg"; shop examples keep the trade/bulk character). Keep idempotency and
  mt_srand(20261223) determinism intact.

TDD — write each failing test FIRST, confirm it fails, implement, confirm
it passes:
1. central/tests/CatalogTest.php:
   - testSchemesFilterByAudience: audience=shop returns only rows with
     audience='shop'; audience=farmer only 'farmer'; no param returns all;
     audience=banana -> 422 invalid_audience.
2. central/tests/SeedTest.php (or CatalogTest): seedDemo produces >=2 shop
   schemes AND >=2 farmer schemes.
3. central/frontend/src/__tests__/pages.test.tsx: CatalogPage renders the
   segmented control defaulting to Shops (farmer scheme NOT visible),
   mocks GET /v1/catalog/schemes?audience=shop; clicking "Farmers" fires
   GET ...?audience=farmer and renders the farmer scheme.

Verification before committing (run ALL, all must pass):
- podman-compose exec? No — use: podman exec krushikendra_central_1 central/vendor/bin/phpunit -c central/phpunit.xml
  (if containers are down: podman-compose up -d first)
- cd central/frontend && npm test -- --run && npm run build
- diff docs/design/ui-tokens.css central/frontend/src/styles/tokens.css  (must be empty)
- Retailer app untouched: no changes under backend/ or frontend/ except none —
  this task is central-only.

Commit message: feat(central): audience switch (shops/farmers) on catalog
Report: files changed, test command + result. Do not start any other task.
```

## What this pins (so nothing drifts)

| Decision | Pin |
|---|---|
| Control type | Segmented tabs (Option A, approved) — not a dropdown |
| Location | Inside the existing "SKU Catalog" card, below the products table |
| Neutrality | Products table never filtered by audience |
| Contract | `GET /v1/catalog/schemes?audience=` optional param, `422 invalid_audience` |
| Migration | Idempotent `ADD COLUMN IF NOT EXISTS` (existing dev DB already has the table) |
| Scope | Central-only; the Promotional Schemes card just gains an audience pill |
| Anti-patterns | No polling, no new deps, tokens untouched, retailer untouched |

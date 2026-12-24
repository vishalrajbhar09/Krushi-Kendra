# Antigravity Kickoff — Krushi Kendra Company Central ERP (Demo Edition)

Copy the block below into Antigravity as your first prompt. Then give it one task at a time (see "Execution order").

**Prerequisite:** the Retailer ERP (14 tasks) is already built and committed in this workspace. Do not modify retailer behavior except where Task 4 explicitly says so.

## Kickoff prompt (copy-paste)

```text
Build the Krushi Kendra Company Central ERP (demo edition) in this workspace —
a second PHP 8.4 + MySQL app in central/ that receives real sync from the
existing retailer app plus 3 seeded fake shops, and renders cross-shop
company dashboards on localhost (no commercial deployment, ₹0 budget).

FIRST, read these files completely before writing any code:
1. docs/superpowers/specs/2026-12-23-central-erp-design.md (approved design — source of truth)
2. docs/superpowers/plans/2026-12-23-central-erp.md (implementation plan — follow it)
3. backend/src/Api/FutureController.php (the retailer's 501 stubs FIX the exact
   contract shapes for register-shop and sync/handshake — honor them verbatim)
4. docs/design/ui-tokens.css (copy VERBATIM to central/frontend/src/styles/tokens.css)
5. docs/design/krushi-kendra-design.md (sync contract, (shop_id, event_id) dedup)
6. compose.yaml and backend/Dockerfile (the central service reuses this image)

Then implement the plan in docs/superpowers/plans/2026-12-23-central-erp.md
STRICTLY ONE TASK AT A TIME (Task 1 -> Task 11), following each task's TDD
steps: write the failing test -> run it and confirm it fails -> implement the
minimal passing code -> run the test and confirm it passes -> commit.

Rules:
- Approach A: central/ is a NEW app — PHP 8.4 pure PDO, ZERO Composer
  dependencies on the server (PHPUnit dev-only, vendor/ gitignored), own
  database krushi_central on the shared MariaDB container, compose service
  `central` on port 8081, React 19 + TS + Vite SPA on dev port 5174.
- All central tables InnoDB utf8mb4, idempotent CREATE TABLE IF NOT EXISTS,
  every shop-scoped table keyed by shop_id.
- Sync is browser-mediated (retailer SPA reads its outbox_events, POSTs to the
  central handshake, acks on success) — there is NO server-to-server link and
  NO polling anywhere in either app.
- Ingest is IDEMPOTENT on (shop_id, event_id): a re-sync must never inflate
  dashboards. Batch <= 100 events. Rollup upserts into shop_daily_sales commit
  in the SAME transaction as the raw sync_events rows.
- Conflict policy: NEVER reject. duplicate_client_bill_id and credit-limit
  breaches set conflict_flag/conflict_reason on the event row and ingest
  proceeds (shop wins, central flags).
- Register-shop matches on GSTIN: the seeded pending shop row has GSTIN
  27AABCK1234F1Z5; unknown GSTIN -> 422 shop_not_found. Exact contract:
  {shop_name, gstin, owner_phone} -> {shop_id, central_token}.
- Handshake contract: {shop_id, last_event_id, outbox_batch[]} ->
  {acked_event_ids: int[], central_cursor: int}; shop Bearer token verified
  against central_token_hash.
- Retailer changes are limited to Task 4/5: enrich the bill.created outbox
  payload (line items, category, brand, GST, payment splits, client_bill_id,
  credit snapshot), add udhaar.repayment and mini_store.order events, and add
  POST /v1/outbox/ack (tenant-scoped, <=100 ids). Existing billing tests must
  stay green — update their outbox assertions FIRST, before changing code.
- Seeded fake shops (Demo Agro Traders — Kanpur, Demo Farm Supply — Nashik,
  Demo Kisan Mart — Indore) are written THROUGH Ingest::handshake, never by
  direct INSERT into sync_events. Deterministic generator (mt_srand(20261223)).
  They are labeled SIMULATED in the UI. Demo data only, obviously synthetic.
- Central admin login: admin / secret. Demo-reset guarded by DEMO_MODE=true.
- UI follows the retailer's design system: copy docs/design/ui-tokens.css
  verbatim (diff must be empty), Direction 01 shell (240px sidebar, 72px
  topbar, Fraunces KPI numbers), Direction 02 warm-paper login hero. ENGLISH
  ONLY for the central (the retailer keeps EN/HI). No chart library — CSS bars.
- Keep the deferred order-pooling feature as a 501 not_implemented stub with a
  `contract` block (same convention as the retailer's FutureController).
- No Redis, Kafka, microservices, sharding, replicas, cache tier, or payment
  gateway. Localhost demo only; sharing via cloudflared/ngrok tunnel is fine.
- Keep files small and focused by responsibility; follow the Interfaces block
  of each task exactly (class names and method signatures are fixed).
- After each task, report: files changed, test command + result, and what the
  next task is. Do not proceed to the next task until I say "continue" (or
  proceed if I say "run all tasks").

Start with Task 1 only.
```

## Execution order (11 tasks)

| # | Task | Test command | Deliverable |
|---|---|---|---|
| 1 | Central skeleton: compose 8081, schema, CORS front controller, health | `docker compose exec central central/vendor/bin/phpunit --filter SchemaTest` | 8 InnoDB tables, `(shop_id, event_id)` unique key, `/health` |
| 2 | Admin auth + GSTIN register-shop + shop tokens | `docker compose exec central central/vendor/bin/phpunit --filter RegistryTest` | `admin/secret` login, pending `27AABCK1234F1Z5` → active + token |
| 3 | `sync/handshake` ingest: idempotent, rollups, conflict flags | `docker compose exec central central/vendor/bin/phpunit --filter IngestTest` | Atomic raw+rollup commit, never-reject conflicts, CORS preflight |
| 4 | Retailer outbox enrichment + `POST /v1/outbox/ack` | `docker compose exec php backend/vendor/bin/phpunit` | Enriched `bill.created`, 2 new events, tenant-scoped ack (full suite green) |
| 5 | Retailer sync client + "Sync to Central" button | `cd frontend && npm test -- --run centralSync` | `centralSync.ts` register → push → ack, header action |
| 6 | Central dashboards domain + endpoints | `docker compose exec central central/vendor/bin/phpunit --filter DashboardsTest` | Overview, trend, league, shares, sync health, conflict journal |
| 7 | Catalog, schemes, distributors + order-pool 501 stub | `docker compose exec central central/vendor/bin/phpunit --filter CatalogTest` | Competitor brand never hidden, highlight flags, 501 contract |
| 8 | Seeder: 3 fake shops through the real ingest path | `docker compose exec central central/vendor/bin/phpunit --filter SeedTest` | 30 days deterministic data per shop, idempotent, demo-reset |
| 9 | Central SPA shell, login, dashboard | `cd central/frontend && npm test -- --run && npm run build` | Tokens verbatim, KPI cards, CSS bars, no polling |
| 10 | Central SPA remaining pages | `cd central/frontend && npm test -- --run && npm run build` | Shops (SIMULATED pills), Catalog, Distributors, Sync Events, Future |
| 11 | Cross-app e2e: register, sync, dashboard live | `cd frontend && npx playwright test e2e/central-sync.spec.ts` + full suites | Real bill → Sync → central KPI; second sync does not double count |

## Definition of done
- Retailer PHPUnit suite still green (42 tests), central PHPUnit suite green (Schema, Registry, Ingest, Dashboards, Catalog, Seed), both frontends green (`npm test -- --run && npm run build`), Playwright green including the new `central-sync.spec.ts`.
- Manual smoke: retailer login → create bill → "Sync to Central" → toast "Synced N events" → central login `admin/secret` → dashboard shows the sale → click Sync again → KPI unchanged → Shops page shows 3 SIMULATED fake shops + active `shop_1` → Sync Events conflict journal renders flagged rows.
- `diff docs/design/ui-tokens.css central/frontend/src/styles/tokens.css` is empty.
- Demo-reset wipes synced events and restores pending `shop_1`, keeping the admin user.

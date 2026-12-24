# Design — Krushi Kendra Company Central ERP (Demo Edition)

> Date: 2026-12-23 · Status: draft for approval · Companion to `docs/design/krushi-kendra-design.md` (retailer ERP)

## 1. Intent & why

Build the **company-side Central ERP** that the retailer ERP was designed to federate with (features guide §12: *"Ready for Future Company Central System Connection"*). Purpose is a **project demonstration, non-commercial**: the user wants to show a working company platform that many shop ERPs sync into — with a **real sync path** from the actual retailer app **plus seeded fake shops** so company-wide dashboards look alive. Runs entirely on **localhost** (no VPS, no cloud, ₹0).

The demo's centerpiece moment: *open Central → see 4 shops' data → click **Sync Now** in a real retailer tab → watch its bills flow into the company dashboard live.*

## 2. Goals

1. **Shop provisioning** — implement the reserved `POST /api/auth/register-shop` contract for real: `shop_name, gstin, owner_phone` → `shop_id, central_token`.
2. **Sync ingestion** — implement `POST /api/sync/handshake` for real: `shop_id, last_event_id, outbox_batch` → `acked_event_ids, central_cursor`, idempotent on `(shop_id, event_id)`.
3. **Cross-shop company dashboards** — network sales by day/brand/category, per-shop league table, outstanding Udhaar across shops, expiry/FEFO compliance, sync health (last sync per shop), network mini-store orders.
4. **Multi-brand catalog & schemes (company side)** — company product/brand master, price lists, scheme/offer records with an "eligible highlight" flag that **never hides competitor brands** (features guide §6 neutrality rule).
5. **Distributor / depot registry** — company direct depots and authorized distributors with region coverage (the reference data a shop's supplier comparison reads).
6. **Seeded fake shops** — deterministic seeder creates 3 additional shops with ~30 days of plausible bills/stock/Udhaar so dashboards are never empty.
7. **Same product language** — reuse `docs/design/ui-tokens.css` (Direction 01 Refined + Direction 02 Earth accents) so Central looks like the same family as the retailer app.
8. **One-command local demo** — `docker compose up` runs retailer + central + shared MariaDB together.

## 3. Non-goals (deferred, stubbed)

- **Order pooling / manufacturing rollups / cross-shop procurement aggregation** → `501 not_implemented` stubs with documented contracts (same pattern as the retailer's future-sync stubs).
- **Real server-to-server push** and any production hosting (VPS/cloud) — demo is browser-mediated on localhost.
- **Central → shop write-back** (price pushes, forced updates) — sync is one-directional shop → central in this phase.
- WhatsApp, payments/settlement, GST filing, mobile apps.

## 4. Constraints

- **Stack = retailer stack:** PHP 8.4 + pure PDO + MySQL/MariaDB 11.4, zero Composer deps on the server (PHPUnit dev-only), React 19 + TypeScript + Vite frontend, Vitest + Playwright tests. Reuse patterns already proven: front controller, HMAC session tokens, uniform error envelope with `request_id`, keyset pagination, `shop_id`-style scoping (`central` scopes by `shop_id` on every ingest query).
- **Hosting:** localhost Docker only. One shared MariaDB container with a **second database** `krushi_central` (retailer keeps `krushi_kendra`).
- **Reserved contract shapes are fixed** (retailer's 501 stubs document them; the retailer app already sends exactly these fields):
  - `POST /api/auth/register-shop` — req `{shop_name, gstin, owner_phone}` → res `{shop_id, central_token}`
  - `POST /api/sync/handshake` — req `{shop_id, last_event_id, outbox_batch: [{event_id, event_type, payload_json, created_at}]}` → res `{acked_event_ids: int[], central_cursor: int}`
- **Non-commercial demo data** — fake shops and their data are obviously synthetic (names like "Demo Agro Traders"), never real businesses.

## 5. Approaches considered

| Approach | Summary | Verdict |
|---|---|---|
| **A. Same stack, second app in this repo** | `central/` folder, PHP 8.4 + own MySQL DB, own React SPA reusing tokens, compose service alongside retailer | **CHOSEN** — zero new toolchain, reuses every tested pattern, fastest to a live sync demo, one `docker compose up` |
| B. Modern full-stack (Node/Next.js) | Fresh tech, resume-shiny | Rejected — new language + reimplemented auth/errors/pagination, ~2–3× the work, two stacks in one project |
| C. Static fake dashboard | Pretty charts, no sync | Rejected — user explicitly chose "Both" (real sync + seed); no real `sync/handshake` |

## 6. Decisions (the how, as agreed)

- **Approach A** (user pick) with **real sync + seeded shops** (user pick: "BOTH").
- **Sync direction:** shop → central only. The retailer gains a **"Sync to Central" button** which reads pending `outbox_events` and POSTs them to the central's handshake endpoint **from the browser** (fetch from the retailer SPA → central URL). Browser-mediated is the deliberate localhost substitute for server-to-server; the payload/contract is identical to what a future real push would use. The **central has no sync trigger** — its Sync Health screen only displays per-shop status (`never synced / last sync / pending count`), links the retailer app for the real shop, and marks seeded shops as **simulated**.
- **Enriched outbox payloads (user pick: Option 1) — supersedes "no retailer backend changes":** the retailer's outbox events are enriched so real-shop syncs carry dashboard-grade data. `bill.created` gains line items (product name, category, brand, qty, rate, GST split), payment splits (cash/upi/udhaar totals), `client_bill_id`, and a farmer credit snapshot (`credit_limit`, `udhaar_balance` at sale). New event types: `udhaar.repayment`, `mini_store.order`. Touch points are the outbox insert sites in `backend/src/Domain/Billing.php`, `Crm.php`, `MiniStore.php` + their tests (~3 files + tests). Payloads are **denormalized** (names, not just IDs) — the central needs no product-mapping table in v1.
- **`register-shop` identity (builder-check call):** match on **GSTIN**. The central seeds the real `shop_1` as a `pending` row carrying the retailer's GSTIN (`27AABCK1234F1Z5`); `register-shop` finds that row, flips it to `active`, issues `central_token`. Unknown GSTIN → `422 shop_not_found` (the company provisions shops; no open self-signup in the demo). The retailer stores the returned `shop_id` + `central_token` (localStorage) and sends the token as `Authorization: Bearer` on every handshake.
- **Outbox ack (builder-check call):** new tiny retailer endpoint `POST /integrations/outbox/ack` `{event_ids}` → sets those `outbox_events.status = 'done'`. After a successful handshake the retailer SPA acks the returned `acked_event_ids`. Backlog draining needs no cursor: unacked events stay `pending`, the read endpoint is newest-first `LIMIT 100`, so repeated sync clicks naturally work through any backlog; the handshake stays idempotent. Known limitation (accepted for demo): >100 pending events need multiple clicks.
- **Idempotency & ordering:** `UNIQUE(shop_id, event_id)` on the central's ingest table; `last_event_id` cursor is monotonic per shop; re-sends of already-acked events are silently re-acked (no duplicates). Batch cap ≤100 events per handshake.
- **Conflict policy for offline Udhaar (resolves design-doc open question #1):** **shop wins, central flags.** Central never rejects or rewrites shop money data; if an ingested bill duplicates a `client_bill_id` already seen for that shop, or breaches the synced farmer credit snapshot, ingest still succeeds but the event is marked `sync_conflict` and surfaced in the Sync Events conflict journal for human review. Central is a **reporting mirror with a conflict journal**, not a ledger of record.
- **Derived rollups:** ingest writes the raw event **and** updates `shop_daily_sales` (and network aggregates) in the same transaction — dashboards read pre-aggregated rows, never scan raw events (keeps demo fast and the pattern honest for scale).
- **Auth:** separate central DB `admin_users`; same HMAC-SHA256 token approach as the retailer (shared `Config` pattern, distinct secret). Shop↔central auth uses the `central_token` issued at register-shop (sent as `Authorization: Bearer` on handshake). CORS: central allows the retailer's localhost origins (5173/8080) for handshake only.
- **Seeded shops:** `Bootstrap::seedDemo()` in the central creates 3 fake shops (each with `central_token`, and 30 days of bills/udhaar/stock events written **through the ingest path** so they exercise the real code) + the real `shop_1` row in `pending` state until register-shop activates it.
- **Frontend:** new Vite app `central/frontend/`, reusing `docs/design/ui-tokens.css` verbatim (Direction 01 shell: 240 px sidebar, 72 px topbar, Fraunces KPI numbers; Direction 02 warm-paper for the company hero band). Screens: Login → Dashboard (network KPIs + charts) → Shops (registry, provision, sync health) → Catalog & Schemes → Distributors → Sync Events (raw ingest log + conflict journal) → Future (501 stubs listed).
- **Testing:** PHPUnit for central domain (ingest idempotency, cursor, conflict flagging, register-shop GSTIN match, tenant scoping) + Vitest/Playwright for the SPA; retailer tests updated for enriched payloads + ack endpoint; one e2e spec that registers the real retailer, syncs a real bill, and asserts it appears in the network dashboard with its breakdown.

## 7. Data model sketch (central DB `krushi_central`)

| Table | Purpose |
|---|---|
| `admin_users` | central staff login (HMAC tokens, same pattern) |
| `shops` | registry: `shop_id` (PK), name, gstin, owner_phone, `central_token_hash`, status (`pending/active/suspended`), `last_sync_at`, `last_event_id` |
| `sync_events` | raw ingest mirror: `(shop_id, event_id)` UNIQUE, `event_type`, `payload_json`, `received_at`, `conflict_flag`, `conflict_reason` |
| `shop_daily_sales` | rollup: `(shop_id, day, category, brand)` → qty, gross, gst, udhaar_added; updated transactionally at ingest |
| `company_products`, `brands` | company catalog master + brand registry (with `is_competitor` to enforce highlight-not-hide) |
| `schemes` | offers: product/brand scope, type, value, window, `highlight_eligible` |
| `distributors` | depot/distributor registry: name, type (`company_depot/authorized_distributor`), region, brands carried |
| `sync_conflicts` | journal view of flagged events (can be a view over `sync_events WHERE conflict_flag = 1`) |

Retailer-side changes: **backend outbox enrichment** (fuller `bill.created` payloads + new `udhaar.repayment` / `mini_store.order` events in `Billing.php`, `Crm.php`, `MiniStore.php`) and **one new endpoint** `POST /integrations/outbox/ack` — both small and covered by updated PHPUnit tests; plus a frontend "Sync to Central" button + `central_sync.ts` client (stores `central_token` from register-shop). The existing `501` stubs in `FutureController` remain as the *retailer's* documentation of the contract (the actual endpoints live on the central app).

## 8. Repo layout

```
central/
├── public/index.php          # front controller (mirrors api.php pattern)
├── .htaccess                 # for future non-localhost deploys (documented only)
├── schema.sql                # krushi_central DDL
├── src/                      # Config, Database, Http, Auth, Router + Domain/{Registry,Ingest,Catalog,Dashboards}.php
├── src/Api/                  # controllers
├── tests/                    # PHPUnit (dev-only vendor, same as backend/)
└── frontend/                 # Vite React SPA (tokens.css imported verbatim)
```

Compose gains a `central` service (`php:8.4-apache`, port 8081, same repo mount, `DB_NAME=krushi_central`). Retailer SPA gains the Sync button; `.env.example` documents both DBs.

## 9. Risks / notes

- **CORS + mixed ports** are the fiddliest demo wiring (5173/8080 → 8081); e2e must cover it.
- **Contract drift:** the retailer's `FutureController` contract text is the source of truth for request/response shapes — ingest must accept exactly it (payload *content* inside `outbox_batch` is enriched per §6, shapes are fixed).
- **Demo-only scale:** rollups and batching patterns are real, but no need for queues/cron in the central (ingest is request-driven like the retailer).
- **Accepted limitation:** >100 pending outbox events require multiple sync clicks (newest-first `LIMIT 100`); fine for demo cadence.

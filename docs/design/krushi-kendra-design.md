# Design: Krushi Kendra Retailer ERP (InfinityFree PHP + MySQL Edition)

## 1. Problem & scope

See [krushi-kendra-requirements.md](./krushi-kendra-requirements.md) for the full contract.

- **Core:** POS GST billing with split payment & offline-safe browser queue; batch/FEFO inventory with expiry guard & GRN; farmer Udhaar ledger & neutral multi-brand purchase suggestions.
- **Constraints:** PHP 8.4 + MySQL 8.0 / MariaDB 11.4 on InfinityFree free (5 GB disk, 50,000 hits/day, FTP deploy, no cron/daemons/SSH/non-browser calls), 200–500 bills/day (3× peak = 1,500/day), 4 h offline Cash/UPI blips, strong ACID on bill/stock/Udhaar, best-effort lazy automations.
- **Out of scope:** Central backend implementation, cron/daemon workers, server-to-server WhatsApp sending, sharding/replicas/cache/brokers, payment settlement.

## 2. Scale estimates

| Quantity | Value | Assumption |
|---|---|---|
| Average / peak bills/day | 200–500 / 1,500 | Busy retailer, 3× harvest burst |
| Peak bill rate | 0.15 bills/s | 4× burst factor over 12 h (1,500 / 43,200 × 4) |
| DB write QPS | 5–10 | ~20 rows/bill + occasional CSV/GRN bulk |
| DB read QPS | 40–80 | ~5–10 lookups/bill + on-demand dashboard |
| Storage/day · /year | 2–6 MB · 1–2 GB | Seasonal; masters ~20 MB; 5 GB disk leaves ~2–3 years before archiving |
| InfinityFree hits/day | ~5,000–18,000 | ~10–12 browser requests/bill at 500–1,500 bills/day; ceiling 50,000 |
| WhatsApp server egress | 0 | Browser-generated text/PDF + `wa.me` deep link |

**What the numbers force:** a single MySQL InnoDB database on InfinityFree is sufficient (well below 1k QPS and 5 GB disk). **No sharding, replicas, cache tier, or broker.** Keep endpoint count per screen small and **never poll** — the 50,000 hits/day ceiling is the new capacity constraint, not DB QPS.

## 3. API (entry points)

PHP front controller `api.php` fronting REST/JSON under `/v1` (`.htaccess` rewrites `/v1/*` → `api.php`); browser-originated requests only. Cursor pagination (`limit` default 50, max 100); stable error envelope `{"error":{"code","message","request_id","retryable"}}`. `Idempotency-Key` (24 h TTL in `idempotency_keys`) required on `POST /v1/bills`, `POST /v1/bills/{id}/return`, `POST /v1/grn`.

**Core write — `POST /v1/bills`**

```json
{
  "client_bill_id": "c1-20261223-000123",
  "bill_no": "KK-2026-000123",
  "counter_id": "c1",
  "farmer_id": "f_42",
  "offline_created_at": "2026-12-23T10:12:00+05:30",
  "payment": { "mode": "split", "splits": [
    { "mode": "cash", "amount": 1200 },
    { "mode": "upi", "amount": 800, "ref": "UPI123" },
    { "mode": "udhaar", "amount": 500 }
  ]},
  "items": [ { "product_id": "p_17", "batch_id": "b_9", "qty": 2, "rate": 265, "gst_rate": 0.05 } ]
}
```

```json
200 OK
{ "bill_id": "bill_...", "bill_no": "KK-2026-000123", "total": 2500, "gst_total": 119,
  "udhaar_added": 500, "remaining_credit_limit": 4500, "print_payload": { "...": "A4 + 80mm" } }
```

Single InnoDB transaction: `START TRANSACTION` → dedupe on `(shop_id, idempotency_key)` and `(shop_id, client_bill_id)` → `SELECT ... FOR UPDATE` on the required `batches` rows (or FEFO allocation with row locks) → reject `expiry_date <= CURDATE()` (`422 expired_batch`) → decrement `qty_on_hand` (`CHECK >= 0`) → verify Udhaar credit limit (`409 credit_hold`) → insert `bills`, `bill_items`, `stock_movements(sale)`, `udhaar_entries`, `outbox_events`, `idempotency_keys` → `COMMIT`. Edit/delete/return reverse the same rows in one transaction.

**Other endpoints:** `/v1/auth/{login,logout,me,demo-reset}`; `GET /v1/products` (FULLTEXT/FTS + cursor); `/v1/stock/{opening,adjust,import-csv,template}`; `/v1/farmers`, `/v1/udhaar/{id}/repayment`, `/v1/udhaar/{id}/reminder`; `/v1/purchase-orders`, `/v1/grn`, `/v1/suggestions/purchase`; `/v1/alerts`, `/v1/reports`, `/v1/automations/run` (lazy due-job drain), `/v1/backup/export` (owner download); `/v1/assistant/query`; `/v1/mini-store/orders`. Reserved 501 stubs: `POST /api/auth/register-shop`, `POST /api/sync/handshake`.

## 4. High-level design

Rendered diagram: [`krushi-kendra-architecture.html`](../../krushi-kendra-architecture.html) (updated for PHP + MySQL + request-triggered drain).

| Component | Type | Justification |
|---|---|---|
| Browser SPA (React, built locally, uploaded static) | Frontend | 1–3 terminals; Web Speech API voice billing/enquiry; offline localStorage/IndexedDB queue; A4/80 mm print; `wa.me` links |
| PHP 8.4 front controller + session auth | Backend/Security | Only runtime InfinityFree supports; zero Composer deps; `shop_id` from signed session |
| Domain modules (Billing, Inventory, CRM, Procurement, Reports, Automations, Assistant) | Backend | Pure-PDO classes in one deployable; InnoDB transactions keep bill/stock/Udhaar ACID |
| Request-triggered Job Drain (lazy) | Backend | Replaces cron/daemons: on authenticated requests, claim due `jobs`/`outbox_events` with `SELECT ... FOR UPDATE SKIP LOCKED`, bounded ≤10 items / ≤2 s, throttled ≥60 s per shop |
| WhatsApp Draft Adapter + Browser `wa.me` | External | No server-to-server sending (bot challenge); produces bill text/PDF and consent-gated reminder drafts for owner to send from browser/phone |
| MySQL 8 / MariaDB 11.4 (`shop_id` on all tables) | Store | InnoDB row locks, `CHECK(qty_on_hand >= 0)`, `UNIQUE(shop_id, client_bill_id)`, ~1–2 GB/year within 5 GB |
| Manual Encrypted Backup Export | External | Admin streams dump to owner's machine; no cron/offsite agent on free hosting |

## 5. Data model

**MySQL 8.0 / MariaDB 11.4, InnoDB, `utf8mb4`** — one database per shop. Every table has `shop_id` (future central merge key is `(shop_id, entity_id)`).

| Table | Primary key | Key indexes / access pattern |
|---|---|---|
| `shops`, `users` | `shop_id`, `user_id` | `UNIQUE(username)`; GSTIN & licence JSON |
| `products` | `product_id` | `UNIQUE(shop_id, sku)`, `UNIQUE(shop_id, barcode)`, `FULLTEXT(name, crop_tags)` |
| `batches` | `batch_id` | **`idx_batches_fefo (shop_id, product_id, expiry_date, qty_on_hand)`** → `SELECT ... FOR UPDATE` FEFO; `CHECK(qty_on_hand >= 0)` |
| `stock_movements` | `movement_id` | `(shop_id, created_at)`, `(shop_id, batch_id)` |
| `bills` | `bill_id` | `UNIQUE(shop_id, bill_no)`, `UNIQUE(shop_id, client_bill_id)` → offline dedupe; `(shop_id, created_at)` |
| `bill_items`, `expenses` | `item_id`, `expense_id` | `(bill_id)`, `(shop_id, created_at)` |
| `farmers`, `udhaar_entries` | `farmer_id`, `entry_id` | `(shop_id, mobile)`, `(shop_id, credit_hold)`; `(shop_id, farmer_id, created_at)` |
| `suppliers`, `purchase_orders`, `grns`, `grn_lines` | `*_id` | `(shop_id, supplier_id)`, `(shop_id, po_id)` |
| `idempotency_keys` | `(shop_id, idempotency_key)` | `request_hash`, `expires_at` (24 h TTL) |
| `outbox_events` | `event_id` | `(status, next_attempt_at)` → WhatsApp drafts, conflicts, future sync |
| `jobs` | `job_id` | `UNIQUE(dedup_key)`, `lease_owner`, `lease_until`, `attempts`, `status` |
| `audit_log` | `audit_id` | `(shop_id, entity_type, entity_id, created_at)`; mandatory `reason` |

**No shard key:** one shop = one MySQL DB; `shop_id` is the future federation key if central stores many shops.

## 6. Key decisions & trade-offs

| Decision | Solves | Worsens | Change it when |
|---|---|---|---|
| PHP 8.4 pure PDO + MySQL on InfinityFree | Runs on free $0 hosting; InnoDB row locks handle concurrent counters; zero Composer/server CLI | No daemons/cron/SSH; must develop & test in Docker locally, deploy via FTP | >50,000 hits/day, >5 GB DB, or need real scheduled jobs → VPS + Python/Node worker |
| Request-triggered lazy job drain instead of cron/daemon | Works with zero background processes; dedup + leases + DLQ in MySQL | Automations run only when someone opens the app — no guaranteed daily closing if shop is closed | Missed daily summaries >1/week, or outbox age >15 min → VPS with cron/daemon |
| InnoDB `SELECT ... FOR UPDATE` FEFO txn | Atomic bill/batch/Udhaar with row-level concurrency across counters | Slightly slower than SQLite on one machine; lock waits under heavy contention | Bill p99 >300 ms sustained or lock waits >50 ms → tune indexes / split read load |
| Browser `wa.me` + copy drafts instead of server-to-server WhatsApp | Bypasses InfinityFree JS-cookie bot challenge; zero server egress | Owner must tap Send in WhatsApp; no unattended reminders | Need unattended sending at scale → official WhatsApp Business Cloud API from a VPS |
| Manual encrypted backup export instead of offsite agent | Fits no-cron/no-SSH shared hosting; owner controls offsite copy | RPO = last manual export (human discipline), not automatic | Backup older than 48 h more than once → nightly cron WAL/dump upload on VPS |
| Offline queue keyed by `client_bill_id` + `Idempotency-Key` (CP on conflict) | 4 h Cash/UPI offline with zero duplicate bills on replay | Offline Udhaar exceeding limit is rejected on replay (`409 credit_hold`) | Offline credit sales must always be accepted → AP reconciliation on central backend |

## 7. Failure modes & degradation

| Failure | Detection | Degradation / user experience | Recovery |
|---|---|---|---|
| Internet down (≤4 h) | `navigator.onLine` + failed fetch | Full POS/stock/FEFO/Udhaar locally in browser; Cash/UPI bills queue with UUID `client_bill_id`; UI shows "Offline Safe — Cash/UPI only"; drafts/reminders queue in `outbox_events` | On reconnect, flush queue with jittered backoff; MySQL dedupes on `client_bill_id` + `Idempotency-Key`; `409 credit_hold` surfaces operator alert |
| No cron / nobody opens app | `jobs.scheduled_for < NOW()` | Daily closing summary generated on first request after closing time; reminders/draft POs/campaigns generated on demand in Automations page | Owner opens app; bounded drain ≤10 items / ≤2 s, throttled ≥60 s per shop; DLQ for manual review |
| WhatsApp blocked / QR expired | Browser `wa.me` fails or owner cancels | Bill saved & printed; "Send on WhatsApp" copies text + opens `wa.me` in owner's own browser/phone | No server retries; draft remains in `outbox_events` until owner sends |
| Two counters bill last unit of same batch | `SELECT ... FOR UPDATE` + InnoDB lock wait | Second transaction waits, then gets remaining FEFO batch or `422 out_of_stock`; stock never negative (`CHECK`) | Jittered retry ≤2 attempts; alert if lock wait >300 ms |
| InfinityFree 50,000 hits/day approached | Daily hits in control panel / server-side hit counter | Disable dashboard auto-refresh; batch API calls; static assets cached with `.htaccess` headers | Reduce chattiness; migrate to VPS if sustained |
| MySQL full / DB error | `SHOW TABLE STATUS`, disk quota 5 GB | POS shows read-only banner; owner exports backup and archives >2-year-old `bills`/`stock_movements` | Restore/import via phpMyAdmin; RTO ≤2 h using manual encrypted export |
| Reconnect flush storm | Browser queue depth >50 | Flush capped at 10 bills/s with jitter; POS stays responsive | Pending bills remain in localStorage until acknowledged by server |

## 8. Scale evolution

- **Current bottleneck:** InfinityFree's **50,000 hits/day** and **no scheduled jobs**, not DB QPS or disk.
- **10× / more shops or automated messaging:** move to a small VPS (PHP + MySQL or Python/FastAPI), add a real cron/systemd worker for the 5 automations and official WhatsApp Business Cloud API, add nightly encrypted offsite backups.
- **100× / Company Central:** keep per-shop local DBs; provision via `POST /api/auth/register-shop`, sync via `POST /api/sync/handshake` with `(shop_id, event_id)` dedup.
- **Signals to evolve:** daily hits >40,000; DB >4 GB; automations missed >1/week; bill p99 >300 ms; need for unattended WhatsApp delivery.

**Coverage sweep:** media (A4/80 mm generated in browser from `print_payload`; no blob store), IDs (`client_bill_id` UUID + monotonic per-shop `bill_no`), search (MySQL `FULLTEXT` + indexed barcode/SKU), logs (PHP error log + `audit_log`; no distributed logging), SLOs (bill p99 <300 ms, 4 h offline, ≤50,000 hits/day, manual backup RPO).

**Open questions:** (1) central-sync conflict policy for offline Udhaar; (2) owner's daily backup routine; (3) exact GST composition/cess rules per state.

## 9. Validation — quality bar (0–5)

| Dimension | Score | Note |
|---|---|---|
| Fundamentals | 5 | InnoDB ACID, CP on offline conflict, explicit shared-hosting limits |
| Building blocks | 5 | Row locks, lazy leased drain, idempotency, static SPA + front controller |
| Requirements | 5 | Re-scoped cleanly; 3 core features, quantified NFRs, explicit out-of-scope |
| Trade-offs | 6→5 | 6 rows with concrete numeric/observable triggers |
| Numbers | 5 | QPS, storage, hits/day derived from stated assumptions |
| Failure | 5 | Degradation for internet, no-cron, WhatsApp, concurrency, hits cap, disk |
| Collaboration | 5 | Constraint change acted on explicitly |
| Coverage | 4 | Central-sync conflict policy and manual backup discipline remain open |

**Total: 39/40. Weakest dimension: Coverage** — raise to 5 by defining central-sync conflict resolution and an enforced backup reminder before connecting the central backend.

**Weakest point of this design:** no cron or background process on InfinityFree means automations and WhatsApp are **owner-triggered**, not automatic — the shop owner must open the app daily and tap Send; if that is unacceptable, move to a VPS.

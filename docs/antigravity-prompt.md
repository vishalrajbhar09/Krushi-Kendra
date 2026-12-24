# Antigravity Kickoff — Krushi Kendra Retailer ERP (InfinityFree PHP + MySQL Edition)

Copy the block below into Antigravity as your first prompt. Then give it one phase/task at a time (see "Execution order").

## Kickoff prompt (copy-paste)

```text
Build the Krushi Kendra Retailer ERP & Multi-Brand Marketplace in this workspace
for InfinityFree free shared hosting.

FIRST, read these files completely before writing any code:
1. docs/design/krushi-kendra-requirements.md
2. docs/design/krushi-kendra-design.md
3. docs/design/krushi-kendra-ui-design.md (mandatory visual spec)
4. docs/design/ui-tokens.css (exact tokens — copy to frontend/src/styles/tokens.css)
5. krushi-kendra-ui-preview.html (static visual reference of every screen)
6. docs/superpowers/plans/2026-12-23-krushi-kendra-erp.md
7. krushi-kendra-architecture.html (component relationships)

Then implement the plan in
docs/superpowers/plans/2026-12-23-krushi-kendra-erp.md
STRICTLY ONE TASK AT A TIME (Task 1 -> Task 14), following each task's TDD steps:
write the failing test -> run it and confirm it fails -> implement the minimal
passing code -> run the test and confirm it passes -> commit.

Rules:
- Hosting target is InfinityFree free: PHP 8.4 + MySQL 8.0 / MariaDB 11.4,
  5 GB disk, 50,000 hits/day, free SSL, FTP deploy. NO Python/Node, no cron,
  no daemons, no SSH/Composer/npm on server, no non-browser API calls
  (JS-cookie bot challenge).
- Backend: PHP 8.4 pure PDO with ZERO Composer dependencies on the server.
  Front controller api.php + .htaccess rewrites /v1/* -> api.php. Local
  Docker Compose (php:8.4-apache + mariadb:11.4) is for dev/test only;
  PHPUnit is a dev-only dependency and vendor/ is never uploaded.
- Frontend: React 19 + TypeScript + Vite + Vitest + Playwright. Build locally
  (npm run build) and upload frontend/dist via FTP. NO polling loops to stay
  under 50,000 hits/day.
- UI design is NOT free-form: implement docs/design/krushi-kendra-ui-design.md
  and docs/design/ui-tokens.css verbatim, using krushi-kendra-ui-preview.html
  as the pixel/layout reference (Direction 01 Refined: sage #e8eee5 canvas,
  white cards, deep forest #104320, 240px sidebar, 72px topbar, 4 KPI cards,
  8+4 grid, Fraunces big numbers + Hanken Grotesk UI + Geist Mono eyebrows;
  Direction 02 Earth: warm paper #ece5d7 / #fbf8f0 / #3e4420 for login hero,
  seasonal strip and invoices). No dark theme, no neon gradients, no fake
  WhatsApp "Sent" labels, no auto-order buttons, WCAG AA contrast, 44px touch
  targets, EN/HI persists in localStorage.
- Every table has shop_id. Never accept shop_id from a request body; derive it
  from the authenticated signed session token.
- Bill creation, edits, returns, stock adjustments and GRN each run in ONE
  InnoDB transaction with SELECT ... FOR UPDATE row locks on FEFO batches,
  maintaining bill <-> batch stock <-> Udhaar consistency. Expired batches are
  blocked; CHECK(qty_on_hand >= 0) is a DB-level guardrail.
- Idempotency: Idempotency-Key (24 h TTL) + UNIQUE(shop_id, client_bill_id)
  make offline Cash/UPI bill replays safe; uniform error envelope on every
  endpoint.
- No cron/daemon: implement a request-triggered lazy job drain over jobs and
  outbox_events (dedup_key, lease_until, <=10 items / <=2 s, >=60 s throttle,
  backoff + jitter, DLQ after 3 attempts). WhatsApp is browser-initiated
  (wa.me deep link + copy draft), never server-to-server. Automated messaging
  and unattended daily summaries are explicitly out of scope.
- Manual owner-exported encrypted backup (AES-256-GCM streamed SQL dump), no
  offsite backup agent.
- NO Redis, Kafka, Celery, Airflow, microservices, sharding, replicas, cache
  tier, service mesh, or payment gateway integration. Future Company Central
  sync is only a documented 501 stub (/api/auth/register-shop,
  /api/sync/handshake).
- Keep files small and focused by responsibility; follow the Interfaces block
  of each task exactly (class names and method signatures are fixed).
- After each task, report: files changed, test command + result, and what the
  next task is. Do not proceed to the next task until I say "continue" (or
  proceed if I say "run all tasks").

Start with Task 1 only.
```

## Execution order (14 tasks)

| # | Task | Test command | Deliverable |
|---|---|---|---|
| 1 | Dev stack, InnoDB schema, PDO transactions | `docker compose exec php vendor/bin/phpunit --filter DatabaseTest` | Idempotent `Bootstrap::migrate`, `Database::transaction`, stock `CHECK` |
| 2 | `api.php`, `.htaccess`, login, tenancy, error envelope | `docker compose exec php vendor/bin/phpunit --filter AuthTest` | `Router`, `Auth`, `ShopContext` |
| 3 | Products, batches, FEFO & FULLTEXT search | `docker compose exec php vendor/bin/phpunit --filter FefoTest` | `Inventory::allocateFefo` |
| 4 | Billing & GST engine + idempotency | `docker compose exec php vendor/bin/phpunit --filter Billing` | Atomic bill, edit/delete/return, A4 + 80 mm print payload |
| 5 | Farmer CRM & Udhaar ledger | `docker compose exec php vendor/bin/phpunit --filter UdhaarTest` | Credit Hold, repayments, ledger |
| 6 | Stock entry, reasons, CSV import | `docker compose exec php vendor/bin/phpunit --filter StockCsvTest` | Barcode entry, audit, transactional CSV |
| 7 | Multi-brand compare, POs, GRN | `docker compose exec php vendor/bin/phpunit --filter GrnTest` | GRN-gated stock, read-only suggestions |
| 8 | Lazy job drain, outbox/DLQ, encrypted backup | `docker compose exec php vendor/bin/phpunit --filter 'JobsOutboxTest\|BackupTest'` | No-cron drain, offline replay conflicts, AES-256-GCM dump |
| 9 | Dashboard, alerts, reports, 5 automations | `docker compose exec php vendor/bin/phpunit --filter ReportsAutomationsTest` | Financials, CSV export, lazy drafts |
| 10 | WhatsApp `wa.me` drafts, print, voice enquiry | `docker compose exec php vendor/bin/phpunit --filter IntegrationsTest` | Browser-sent drafts, EN/HI enquiry cards |
| 11 | Frontend shell, login, i18n, tour, dashboard | `cd frontend && npm test -- --run` | EN/HI toggle, 7-step tour, on-demand dashboard |
| 12 | POS UI, split pay, offline queue | `cd frontend && npm test -- --run && npx playwright test e2e/billing.spec.ts e2e/offline.spec.ts` | F2/F9, offline Cash/UPI replay |
| 13 | Remaining UI pages + Mini-Store + backup UI | `cd frontend && npx playwright test e2e/operations.spec.ts` | Inventory, CRM, GRN, reports, automations, 7-step fulfilment |
| 14 | Hardening, InfinityFree runbook, full pass | `docker compose exec php vendor/bin/phpunit && cd frontend && npm test -- --run && npx playwright test` | Backup drill, FTP/SSL runbook, future sync stubs |

## Definition of done
- All PHPUnit and frontend test suites pass, including Playwright E2E against the local Docker stack for billing, offline replay, CSV import, Udhaar, GRN and mini-store fulfilment.
- Deployable to InfinityFree by FTP upload only: `api.php`, `.htaccess`, `backend/src/`, `frontend/dist/`; zero Composer/npm on server.
- Manual smoke test in a browser: bill with Cash + UPI + Udhaar split, print A4 and 80 mm, switch EN/HI, replay the 7-step tour, disconnect internet and bill Cash/UPI, reconnect and confirm exactly one bill exists, export encrypted backup and restore via phpMyAdmin.

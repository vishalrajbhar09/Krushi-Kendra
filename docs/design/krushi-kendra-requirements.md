# Requirements — Krushi Kendra Retailer ERP & Multi-Brand Marketplace (InfinityFree Edition)

> One sentence: a PHP + MySQL agriculture retailer ERP hosted on InfinityFree free shared hosting that creates GST bills at the counter, enforces batch/FEFO stock and Udhaar credit rules, and keeps offline Cash/UPI billing and WhatsApp drafts working within shared-hosting limits.

Scope confirmed with the user: **Standalone now, central later**; **busy retailer (200–500 bills/day per shop)**; **minutes-to-hours offline blips (Cash/UPI only)**; **backend rewritten to PHP 8.4 + MySQL for InfinityFree free hosting**.

**Constraint change (invalidates earlier Python/SQLite plan):** InfinityFree free provides PHP 8.4 + MySQL 8.0 / MariaDB 11.4 (5 GB disk, 50,000 hits/day, free SSL, FTP/file manager, .htaccess) and **does not** support Python/Node, long-running processes, cron jobs, SSH/Composer/npm on the server, remote MySQL, mail(), or non-browser API clients (mandatory JS-cookie bot challenge). SQLite files are capped at 10 MB, so MySQL is mandatory.

## Functional requirements (core, 3)

- [ ] **Create, edit, return POS bills** — GST tax invoice (A4) and 80 mm thermal slip, Cash/UPI/Card/Udhaar split payments, barcode/voice product selection, F9 quick bill, and Offline Safe Mode (Cash/UPI only while offline).
- [ ] **Enforce batch & expiry inventory control** — FEFO allocation with 45-day near-expiry priority, automatic blocking of expired batches, barcode stock entry, bulk CSV import, GRN-verified purchasing, and mandatory-reason audited adjustments.
- [ ] **Manage farmer Udhaar & multi-brand buying** — owner-approved credit limits with automatic Credit Hold, partial/full Cash/UPI repayments, consent-gated WhatsApp reminder drafts (open/copy in browser), neutral supplier price/MOQ/freight comparison, and read-only smart purchase suggestions (never auto-order).

## Non-functional requirements

- **Scale:** 200–500 bills/day/shop (1–3 counter terminals); 3× seasonal peak = 1,500 bills/day; read:write ≈ 5:1–10:1; **InfinityFree daily hits ≤ 50,000** (design budget: ≤ 12 browser requests/bill ≈ 18,000 hits/day at peak, leaving headroom).
- **Latency target:** p99 < 300 ms for bill creation (local region PHP + MySQL); p99 < 100 ms for product/barcode lookup; p99 < 500 ms for dashboard. No polling loops — dashboard loads on demand.
- **Availability:** InfinityFree's ~99.9% uptime; **4 h** Cash/UPI offline operation in the browser with zero committed-data loss on reconnect (local RPO = 0, local RTO ≤ 60 s).
- **Consistency:** strong ACID (MySQL InnoDB) within a shop for bill ↔ batch stock ↔ Udhaar ledger; read-your-writes across counter terminals. **Best-effort lazy** (not scheduled) for automations and WhatsApp drafts, triggered on authenticated browser requests.
- **Durability:** zero loss of committed bills, stock movements, or Udhaar entries in MySQL; **manual owner-exported encrypted backup** via admin "Download Backup" (recommended daily; RPO = last manual export, RTO ≤ 2 h via phpMyAdmin import). No automatic offsite backup agent exists on free hosting.
- **Security / regulatory:** GSTIN and licence details on invoices; farmer PII and opt-in consent; per-shop username/password auth, free SSL (HTTPS), password hashing + signed session tokens, audit log for stock adjustments.

## Out of scope (explicit)

- Company Central Backend implementation; only `register-shop` and `sync/handshake` interface hooks are reserved (and cannot be called by non-browser clients under InfinityFree's bot challenge).
- Background daemons, cron-scheduled automations, server-to-server WhatsApp Web sending, webhooks, email, remote MySQL, sharding, replicas, cache tier, Kafka/Celery/Airflow, microservices, payment-gateway settlement.
- Deep design of deferred features: full campaign broadcasting, server-side Voice Enquiry AI (browser Web Speech API + text query only), Digital Mini-Store public URL (owner-shared browser page on same host), Hindi voice models, 7-step guided tour beyond UI.

## Assumptions

- Each shop has **one InfinityFree account with one MySQL database**; `shop_id` is stored on every table for a possible later multi-shop merge, but only one shop's data lives in this DB.
- Frontend is built locally (`npm run build`) and uploaded with the PHP files via FTP/File Manager; no Composer/npm runs on the server. PHP uses **pure PDO with zero Composer dependencies**.
- UPI and Card payments are operator-entered; GST rates are owner-configured per product; no government GST API.
- WhatsApp interaction is **browser-initiated** (`wa.me` deep link or copy text) because InfinityFree blocks non-browser clients; automated sending is replaced by in-app draft generation + outbox/DLQ that the owner triggers from their browser.
- Local dev/test stack: Docker Compose with PHP 8.4 + MariaDB 11.4 + PHPUnit/Vitest/Playwright, so E2E is not blocked by InfinityFree's JS-cookie challenge.

## Key numbers (→ scale estimates)

- Peak bill writes: **0.15 bills/s** (4× burst over 12 h at 1,500 bills/day); ~20 rows/bill → **5–10 DB write QPS**.
- Peak reads: **40–80 QPS**; read:write ≈ 5:1–10:1.
- Storage: **~2–6 MB/day** at peak, **~1–2 GB/year** — within 5 GB disk limit (plan for periodic archive of >2-year-old rows).
- Browser hits: **~5,000–18,000 hits/day** at 500–1,500 bills/day — under the 50,000/day ceiling.
- WhatsApp egress: **0 bytes server-side**; PDF/text generated in browser (a bill PDF ~100 KB downloaded/printed locally).

# Krushi Kendra Retailer ERP & Multi-Brand Marketplace

Standalone, shop-isolated agricultural retailer ERP built with **PHP 8.4 (pure PDO, zero server Composer deps) + MySQL 8.0 / MariaDB 11.4** and **React 19 + TypeScript + Vite**, designed for InfinityFree free shared hosting.

## Key Capabilities

- **POS GST Billing (`F2` barcode, `F9` quick bill):** Split Cash / UPI / Card / Udhaar payments, FEFO batch picking, automatic expired-batch blocking (`422 expired_batch`), Credit Hold enforcement (`409 credit_hold`), A4 warm-paper GST tax invoice + 80 mm thermal slip, and 4 h Offline Safe browser Cash/UPI queue with `client_bill_id` + `Idempotency-Key` deduplication.
- **Inventory & Batch FEFO:** 45-day near-expiry prioritization, `SELECT ... FOR UPDATE` row locks + `CHECK (qty_on_hand >= 0)`, opening stock, mandatory-reason audited adjustments, and transactional all-or-nothing CSV import.
- **Farmer CRM & Udhaar:** Credit limits with automatic Credit Hold, Cash/UPI repayments in one InnoDB transaction, and consent-gated `wa.me` reminder drafts.
- **Multi-Brand Procurement & GRN:** Neutral landed-cost supplier comparison (Company Depot flagged, all brands visible), read-only low-stock suggestions (never auto-orders), POs, and batch/expiry-verified GRN.
- **Reports, Lazy Automations, Voice Enquiry & Mini-Store:** P&L + CSV export, request-triggered lazy job drain (`<=10` items / `<=2s`, `>=60s` throttle, DLQ after 3 attempts), EN/HI Web Speech + text enquiry, 7-step owner-confirmed Mini-Store fulfilment, and AES-256-GCM encrypted SQL backup export.

## Quick Start

See [docs/runbook.md](docs/runbook.md) for local Docker/Podman setup, test commands, InfinityFree FTP deployment, and backup drills.

## Architecture & Design Specs

- [docs/design/krushi-kendra-requirements.md](docs/design/krushi-kendra-requirements.md)
- [docs/design/krushi-kendra-design.md](docs/design/krushi-kendra-design.md)
- [docs/design/krushi-kendra-ui-design.md](docs/design/krushi-kendra-ui-design.md)
- [krushi-kendra-architecture.html](krushi-kendra-architecture.html)
- [krushi-kendra-ui-preview.html](krushi-kendra-ui-preview.html)

# Antigravity UI Handoff — Krushi Kendra (Design Reference → Frontend)

Copy-paste this prompt into Antigravity to implement the frontend UI (Tasks 11–13 of the main plan), or append it to the main kickoff prompt in `docs/antigravity-prompt.md`.

```text
Implement the Krushi Kendra Retailer ERP frontend to the supplied UI design —
do NOT invent a new visual style.

READ FIRST (mandatory, in order):
1. docs/design/krushi-kendra-ui-design.md       <- screen-by-screen spec + acceptance checklist
2. docs/design/ui-tokens.css                    <- exact tokens & base primitives
3. krushi-kendra-ui-preview.html                <- static visual reference of every screen
4. docs/superpowers/plans/2026-12-23-krushi-kendra-erp.md (Tasks 11-13)
5. docs/design/krushi-kendra-design.md          <- API endpoints & guardrails

Copy docs/design/ui-tokens.css verbatim to frontend/src/styles/tokens.css and
build to it. Visual contract:
- Direction 01 "Refined" (primary app): sage canvas #e8eee5, white #ffffff
  cards, 1px #e3eade borders, deep forest #104320 brand, ink #12291b,
  muted #5f6b5f; 240px fixed white sidebar, 72px topbar, 4 quiet KPI cards
  with Fraunces 36px numbers, 8+4 content grid, Hanken Grotesk body,
  Geist Mono uppercase eyebrows/codes.
- Direction 02 "Earth / Warm paper" (login hero, Market & Season strip,
  A4/80mm print): #ece5d7, #fbf8f0, #f3ebe2, #3e4420 ink, #62605b,
  #a8a173 season-line accent.
- Status pills: Healthy (#e8eee5/#104320), Near Expiry ≤45 days
  (#fbf4e4/#8a5a0a), Expired & Credit Hold (#fdf0ee/#9b3027), Offline Safe
  / WhatsApp draft (#eaf2f5/#24566b).
- Components: KPI card, data table, status pill, split-payment panel, FEFO
  batch picker, alert bell popover, offline banner, 7-step Guide Tour,
  toasts, reason-required modal, print preview.

Screens (12): Login, Dashboard, POS Billing, Inventory (Products/Batches/
Movements + CSV), Farmers & Udhaar, Purchase & GRN, Reports, Automations &
WhatsApp Drafts, Voice Enquiry, Mini-Store & 7-step fulfilment, Backup,
A4 + 80 mm print forms. Every screen loads data on demand — NO polling
intervals (InfinityFree 50,000 hits/day cap).

Hard rules:
- No dark theme, no neon gradients, no heavy shadows.
- Expired batches never displayed as selectable in POS; forced expiry ->
  422 expired_batch toast; credit limit -> 409 credit_hold banner.
- Offline Safe banner disables Udhaar/Card, queues Cash/UPI with
  client_bill_id + Idempotency-Key, shows queued count.
- WhatsApp controls say "Open wa.me draft ↗" / "Copy bill text" — never
  "Sent"; automation cards say "Generated on request" (no cron).
- Suggestions never auto-order; POs are draft only; GRN verifies batch &
  expiry before stock is added.
- EN/HI toggle persists in localStorage with Noto Sans Devanagari fallback;
  WCAG AA contrast; >=44px touch targets; F2 barcode, F9 quick bill, Esc
  close modal; focus ring #104320.

Follow Tasks 11 -> 12 -> 13 TDD steps (failing test -> implement -> pass ->
commit). Verify with `cd frontend && npm test -- --run && npx playwright test`.
Report files changed, test results, and the next task after each task.
```

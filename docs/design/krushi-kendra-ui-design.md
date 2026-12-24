# UI Design — Krushi Kendra Retailer ERP (InfinityFree Edition)

> Visual specification derived from `design ui/` references: **Direction 01 "Refined"** (`Palette.png`, `Pasted image.png`) is the primary application language; **Direction 02 "Earth / Warm paper"** (`Palette 02.png`) is used for the login hero, seasonal strip and printed invoices. Antigravity must implement `frontend/` to this spec — no free-form restyling.

## 1. Reference reading (what was extracted)

| Reference | Role in this design |
|---|---|
| `Palette.png` + `Pasted image.png` ("DIRECTION 01 · Refined — closest to the brand") | Fixed left sidebar (`Agrifrika` → `Krushi Kendra`), 72 px topbar with date/greeting/search, 4 quiet KPI cards with large soft-serif numbers, clear data tables, right-hand weather/tasks/inventory context, sage canvas `#e8eee5`, white cards `#ffffff`, deep forest brand `#104320`, ink `#12291b`, muted `#808b80`. |
| `Palette 02.png` ("Direction 02 · Earth" — *"Warm paper, big numbers in a soft serif, and the season drawn as a line"*) | Warm paper `#ece5d7`, cream `#fbf8f0`, `#f3ebe2`, olive `#3e4420`, earth `#62605b`, sage-olive `#a8a173`; typography **Fraunces · Hanken Grotesk · Geist Mono**; used for login hero, seasonal harvest/market strip and A4/80 mm print forms. |
| `Pasted image (2).png` (moodboard) | Agrarian warmth, "Connected agriculture. Shared prosperity." tone, `+ Add product to market` / `Add new crop` primary action language, product cards with `FCFA 460/g` style unit prices → adapted to ₹/kg and batch cards. |

**Adaptation to Krushi Kendra:** the "Crops / Weather / Upcoming tasks" content of the reference becomes **"Stock & Expiry / Market & Season / Today's Tasks & Alerts"** — the same quiet, information-dense agrarian layout serving a retailer instead of a farmer.

## 2. Design tokens (`docs/design/ui-tokens.css` is the source of truth)

### Color

| Token | Hex | Use |
|---|---|---|
| `--kk-canvas` | `#e8eee5` | Main content background (soft sage) |
| `--kk-surface` | `#ffffff` | Cards, tables, sidebar, modals |
| `--kk-surface-subtle` | `#f3f6f2` | Table header, input bg, hover wells |
| `--kk-border` | `#e3eade` | Card/table borders (1 px) |
| `--kk-border-strong` | `#d3d7cd` | Dividers, disabled borders |
| `--kk-brand` | `#104320` | Brand green, primary buttons, active nav |
| `--kk-brand-soft` | `#e8eee5` | Primary button hover bg / active nav tint |
| `--kk-ink` | `#12291b` | Headings, big serif numbers, primary text |
| `--kk-text` | `#3d4a3f` | Body copy (AA contrast on white) |
| `--kk-muted` | `#5f6b5f` | Secondary labels (AA on white; `#808b80` only for decorative eyebrows ≥11 px) |
| `--kk-ok` | `#104320` on `#e8eee5` | Healthy, In stock, Paid |
| `--kk-warn` | `#8a5a0a` on `#fbf4e4` | ≤45-day near expiry, low stock, Credit Hold warning |
| `--kk-danger` | `#9b3027` on `#fdf0ee` | Expired batch, `422 expired_batch`, `409 credit_hold` |
| `--kk-info` | `#24566b` on `#eaf2f5` | Offline Safe, WhatsApp draft, informational |
| `--kk-paper` | `#ece5d7` | Login hero, invoice paper, seasonal strip |
| `--kk-paper-cream` | `#fbf8f0` | Invoice body |
| `--kk-olive` | `#3e4420` | Invoice ink (Direction 02) |
| `--kk-earth` | `#62605b` | Invoice secondary text |
| `--kk-olive-soft` | `#a8a173` | Decorative rules, chart accent |

No dark theme, no neon gradients, no heavy drop shadows. Elevation uses a 1 px border plus `0 1px 2px rgba(18,41,27,0.04)`; modals use `0 12px 32px rgba(18,41,27,0.12)`.

### Typography

- **Display / KPI numbers & greeting:** `Fraunces` (soft serif, optical size, weight 500–600), 32–44 px, letter-spacing `-0.02em`. Fallback `Georgia, serif`.
- **UI / body:** `Hanken Grotesk` (fallback `Inter`, `Noto Sans Devanagari` for Hindi), 13–15 px, line-height 1.45.
- **Eyebrows / codes:** `Geist Mono` (fallback `ui-monospace`), 10–11 px, `text-transform: uppercase`, `letter-spacing: 0.08em` — used for `ACTIVE STOCK`, `BILL NO`, `BATCH NO`, `EXPIRY`, `GSTIN`, `CREDIT HOLD`, status labels.
- Load fonts via CDN in `index.html` but **self-host or fall back gracefully** so POS works offline.

### Spacing, radius, grid

- Base 4 px; card padding 20 px; gutter 24 px; section gap 20 px.
- Radius: cards 12 px, inputs/buttons 8 px, pills 999 px, modals 14 px.
- Sidebar 240 px fixed (68 px icon-only at ≤1024 px); topbar 72 px; content max-width 1440 px, `margin: 0 auto`.
- 12-column grid: KPI row = 4 equal cards; main work area = `8 cols` + `4 cols` context rail (collapses to stacked at ≤1100 px).
- Touch targets ≥ 44 px; focus ring `2px solid #104320`, `outline-offset: 2px`.

## 3. App shell (all authenticated screens)

- **Sidebar** (`--kk-surface`, right border `--kk-border`): Fraunces wordmark `Krushi Kendra` + mono `RETAILER ERP` above; nav groups:
  - `Dashboard` (icon grid)
  - `POS Billing` (receipt)
  - `Inventory` (layers) → Batches, Movements, CSV Import
  - `Farmers & Udhaar` (users)
  - `Purchase & GRN` (truck)
  - `Reports` (chart)
  - `Automations` (spark / WhatsApp drafts)
  - `Voice Enquiry` (mic)
  - `Mini-Store` (store)
  - `Backup` (shield)
  - Footer: `Help & 7-Step Tour`, `EN | हिंदी`, `Logout`, mono `shop_1 · Standalone`.
- **Topbar** (`--kk-surface`, bottom border): left date + `Good afternoon, <Owner>` (Fraunces 22 px); center global search `Search products, batches, farmers, bills…` (`F2` to focus barcode); right **Offline Safe badge** (only when offline), EN/HI toggle, **NotificationBell** with count, primary `+ New Bill` button.
- **NotificationBell popover:** grouped list of expired batches (red), ≤45-day near-expiry (amber), low stock, new Mini-Store orders, Credit Hold farmers; each row is a 1-click link to the filtered screen. Loaded on demand — **no polling** (50,000 hits/day budget).
- **7-Step Guide Tour:** 7 spotlighted tooltips over Sidebar → POS → Batch/FEFO → Split payment → Udhaar → Alerts → Reports; replayable from sidebar footer and topbar help icon; completion stored in `localStorage`.

## 4. Screen-by-screen specification

| # | Screen | Layout & key elements | States / guardrails | API (from PHP plan) |
|---|---|---|---|---|
| 1 | **Login** | Split screen: left 45% warm-paper (`--kk-paper`) hero with Fraunces `Krushi Kendra`, mono `CONNECTED AGRICULTURE · SHARED PROSPERITY`, subtle hand-drawn season line SVG; right white card with username, password, EN/HI selector, `Sign in`. | Wrong password → inline `invalid_credentials` error; `DEMO_MODE` reset link only when enabled. | `POST /v1/auth/login` |
| 2 | **Dashboard** | Greeting + date; 4 KPI cards (`TODAY'S SALES`, `CASH / UPI / UDHAAR`, `EXPIRY ALERTS`, `PENDING UDHAAR`) with Fraunces 36 px numbers; left 8 cols: Cash/UPI/Udhaar bar chart + category share (Seeds, Fertilizers, Pesticides, Bio-Stimulants) + `Today's Tasks` list; right 4 cols: `Market & Season` strip (warm paper, harvest/price notes), `Near-Expiry ≤45 Days`, `Credit Hold`, `New Orders`. | On-demand load + manual `Refresh` only. No auto-refresh interval. | `GET /v1/dashboard`, `/v1/alerts` |
| 3 | **POS Billing** (primary counter screen) | 3 columns: left `Category pills` (All, Seeds, Fertilizers, Pesticides, Bio-Stimulants) + search/barcode input (`F2` autofocus) + product cards showing price, stock, nearest expiry pill; center `Bill table` (Product, Batch, Expiry, Qty, Rate, GST, Amount) with FEFO auto-picked batch + dropdown to choose another unexpired batch; right `Payment panel` with Cash / UPI (ref) / Card / Udhaar split rows, farmer Quick Add, totals with GST breakdown, `F9 · Save & Print` primary button. Below: compact `Today's Bills` strip. | Expired batches never shown/selectable; forced expiry → toast `422 expired_batch`. Credit limit → `409 credit_hold` banner + `Record Repayment` link. Offline → amber `Offline Safe — Cash/UPI only` banner, Udhaar/Card disabled, queue count shown, bills stored with `client_bill_id`. A4 + 80 mm print preview modal + `Send on WhatsApp` (`wa.me` draft). | `POST /v1/bills`, `GET /v1/products`, `/v1/farmers`, `/v1/bills/{id}/print`, `/v1/bills/{id}/whatsapp-draft` |
| 4 | **Inventory — Products & Batches** | Tabs `Products` / `Batches` / `Movements`; search + category filter; clean table `Product · SKU/Barcode · Batch · Expiry · Qty · Status` with status pills `Healthy`, `≤45 days`, `Expired`; top actions `+ Opening Stock`, `Scan Barcode`, `Import CSV`, `Download Template`. | `Adjust Stock` modal requires written `reason` (≥5 chars) → audit log; CSV import shows staged validation errors with line numbers, all-or-nothing. | `GET /v1/products`, `/v1/stock/template`, `POST /v1/stock/{opening,adjust,import-csv}` |
| 5 | **Farmers & Udhaar** | Left farmer list (name, village, mobile, balance pill); right profile header with Fraunces `Udhaar ₹…` + `Credit Limit`, `Credit Hold` pill, `+ Repayment` button, ledger table (date, bill/ref, debit, credit, balance), consent toggle `WhatsApp reminders`. | Credit Hold auto-set at limit; `1-Click Reminder` disabled without consent and opens `wa.me` draft (never claims "sent"); repayment Cash/UPI in one transaction. | `GET/POST /v1/farmers`, `/v1/udhaar/{id}/repayment`, `/v1/udhaar/{id}/reminder` |
| 6 | **Purchase & GRN** | Tabs `Compare Suppliers` / `Purchase Orders` / `GRN`; neutral comparison table `Supplier · Brand · Price/kg · MOQ · Freight · Landed cost · Delivery` with company-depot flag but all brands visible; `Suggestions` panel (read-only, `Draft PO` button creates `status=draft` only); PO → `Receive GRN` modal requiring `batch_no`, future `expiry_date`, `received_qty`. | Missing/expired batch or qty → `invalid_grn_line`, stock unchanged. No auto-order anywhere. | `GET /v1/suggestions/purchase`, `POST /v1/purchase-orders`, `POST /v1/grn` |
| 7 | **Reports** | Date range picker + `Export CSV`; 4 KPI cards (`NET SALES`, `EST. MARGIN`, `OPERATING PROFIT`, `OUTSTANDING UDHAAR`); brand-wise sales & category share bars; Cash collected vs Udhaar chart; expense table + `+ Add Expense`. | Warm-paper header band for printed report; all figures derived from `shop_id`-scoped SQL. | `GET /v1/reports`, `POST /v1/expenses` |
| 8 | **Automations & WhatsApp Drafts** | 5 cards with toggles & mono `LAZY / ON REQUEST` label: Daily Closing Summary, Udhaar Reminders, Expiry/FEFO Guard (always on), Low-Stock Draft POs, Crop-Season Campaigns. Below: `Outbox & DLQ` table (`event`, `status`, `attempts`, `next_attempt`, `Open wa.me draft`). | Explicit note: *No cron on InfinityFree — drafts are generated when you open the app; tap Send in WhatsApp.* No fake "delivered" state. | `GET /v1/automations`, `POST /v1/automations/run` |
| 9 | **Voice Enquiry** | Large mic button + text input (`EN / हिंदी`), conversation cards (`stock`, `price`, `expiry`, `udhaar`) using Web Speech API; quick prompts `Urea stock`, `Near expiry`, `Rameshwar udhaar`. | Unavailable → explicit "Voice search unavailable — type instead", never fabricated answers. | `POST /v1/assistant/query` |
| 10 | **Mini-Store & 7-Step Fulfilment** | Published products grid (paper-style product cards with ₹/kg); `Farmer Orders` kanban/list with 7-step progress (`Order Received → Review → Accepted → Prepared → Handover → Completed` shown as 7 dots/steps per the guide) and `Advance Step` button. | No auto-advance; each step owner-confirmed. | `POST /v1/mini-store/orders`, `PATCH /v1/mini-store/orders/{id}` |
| 11 | **Backup** | Warm-paper card: passphrase input, `Download Encrypted Backup` button, last-export date, restore instructions (phpMyAdmin import), disk usage bar against 5 GB. | RPO note: *RPO = your last export; export daily.* | `GET /v1/backup/export` |
| 12 | **Print forms (A4 + 80 mm)** | A4 GST tax invoice on `--kk-paper-cream` with `--kk-olive` ink, Fraunces shop name, mono `GSTIN / LICENCE NO`, party & line items, GST breakdown, signature; 80 mm thermal slip monochrome with compact lines. | Same data from `print_payload`; browser `window.print()` with `@media print` hiding shell. | `GET /v1/bills/{id}/print` |

## 5. Reusable component contracts

- **KPI card:** mono uppercase eyebrow (10 px) → Fraunces number (36 px, `--kk-ink`) → quiet delta/sublabel (12 px, `--kk-muted`), white surface, 1 px `--kk-border`, radius 12, padding 20.
- **Status pill:** 11 px mono uppercase, tinted bg, 999 px radius, dot 6 px; `Healthy`, `Near Expiry 45d`, `Expired`, `Credit Hold`, `Draft`, `In Stock`, `Offline Safe`.
- **Data table:** `--kk-surface-subtle` sticky header with mono uppercase column labels; 44 px row height; right-aligned numbers with `tabular-nums`; zebra hover `#fafbf8`; no vertical grid lines.
- **Toast:** bottom-right, 4 s auto-dismiss, error toasts persistent until acknowledged for `expired_batch` / `credit_hold` / `billing.conflict`.
- **Modals:** centered 560 px (960 px for print preview), white, 14 px radius, Esc closes, focus trapped; destructive actions require typed reason (stock adjustment) or explicit confirm (bill return/delete).
- **Offline banner:** amber `--kk-info` or warn tint above content, shows `Offline Safe — Cash/UPI only`, queued bill count, `Retry sync` button; queue flush runs with jitter in batches ≤10 and never blocks POS.

## 6. Interaction & accessibility rules

1. **Keyboard:** `F2` barcode focus, `F9` quick bill, `Esc` close modal, arrow keys navigate category pills; all buttons reachable by Tab with visible `--kk-brand` focus ring.
2. **Hindi (EN/HI):** toggle persists in `localStorage`, swaps all labels via `i18n/{en,hi}.ts`, loads `Noto Sans Devanagari` fallback; numbers/bill codes remain Latin; date and currency formatted `₹` in en-IN.
3. **Contrast:** body text `--kk-text` on white ≥ 7:1, `--kk-muted` ≥ 5:1; `--kk-ink` on `--kk-canvas` ≥ 10:1. Never put `#808b80` on white for small body copy.
4. **No fake state:** WhatsApp buttons say `Open WhatsApp draft` / `Copy bill text`, never "Sent"; automation cards say `Generated on request`.
5. **Performance / InfinityFree:** zero polling intervals, lazy-load screen data on navigation, cache static assets with `.htaccess` headers, inline only small SVG icons, avoid large image assets.

## 7. Acceptance checklist for Antigravity

- [ ] Login screen matches Direction 02 warm-paper hero + Direction 01 refined form; EN/HI toggle works and persists.
- [ ] Sidebar + topbar shell matches `Palette.png` / `Pasted image.png` proportions (240 px sidebar, 72 px topbar, 4 KPI cards, 8+4 content grid).
- [ ] Fraunces KPI numbers, Hanken Grotesk body, Geist Mono eyebrows/codes applied consistently.
- [ ] POS enforces visual guardrails: expired batches hidden, Credit Hold & Offline Safe banners, split payment panel, A4/80 mm preview.
- [ ] No dark theme, no polling, no fake WhatsApp "sent" labels, no auto-order buttons.
- [ ] Screens render cleanly at 1440×900 and 1024×768; printable invoice renders on white paper without app chrome.

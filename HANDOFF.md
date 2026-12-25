# Krushi Kendra — Windows Setup Handoff

This guide takes a brand-new Windows machine from "downloaded the repo" to "both apps running in a browser". Follow it top to bottom.

**Repo:** https://github.com/vishalrajbhar09/Krushi-Kendra.git (branch `main`)

---

## What you are running

| Piece | Technology | URL / port |
|---|---|---|
| Retailer ERP (shop app) | PHP 8.4 + Apache in Docker | http://localhost:8080 |
| Company Central ERP | PHP 8.4 + Apache in Docker | http://localhost:8081 |
| Database (both apps) | MariaDB 11.4 in Docker | localhost:3306 |
| Frontends | React 19 + Vite (built into the containers) | served from 8080 / 8081 |

**You do NOT install PHP, Composer, or MySQL on Windows.** Everything server-side runs inside Docker. You only install Git, Docker Desktop, and Node.js.

**Login credentials**

| App | Username | Password |
|---|---|---|
| Retailer (8080) | `owner` | `secret` |
| Retailer farmer portal (8080) | mobile `9811122334` (Sita Devi) | PIN `1234` — first login for `9822244556` creates a PIN |
| Central (8081) | `admin` | `secret` |
| MariaDB (if needed) | `root` | `root_pass` (app user: `kk_user` / `kk_pass`) |

Databases: `krushi_kendra` (retailer) and `krushi_central` (central) — the second one is created automatically on first startup by `db-init/01-krushi-central.sql`.

---

## Step 0 — Install prerequisites (once)

| Tool | Download | Check it works |
|---|---|---|
| **Git for Windows** (includes Git Bash) | https://git-scm.com/download/win | `git --version` |
| **Docker Desktop** | https://www.docker.com/products/docker-desktop/ | `docker --version` and `docker compose version` |
| **Node.js LTS** (includes npm) | https://nodejs.org | `node --version` and `npm --version` |

Notes:
- **Use Git Bash as your terminal** for everything below (it comes with Git for Windows: right-click in the folder → *Open Git Bash here*). Every command here works as-is in Git Bash. In PowerShell, replace `&&` with `;`.
- Docker Desktop needs the **WSL2 backend** (the installer offers it — accept) and a **restart** afterwards. The Docker whale icon must be in the system tray before you run any `docker` command.
- Nothing else is needed. No PHP, no Composer, no MySQL, no Apache.

## Step 1 — Get the code

```bash
git clone https://github.com/jainkavya08/Krushi-kendra.git
cd Krushi-kendra
```

Cloning (rather than "Download ZIP") is preferred — the repo ships a `.gitattributes` that guarantees the Apache config files keep Unix (LF) line endings, which they need to work. ZIP from GitHub is acceptable too.

## Step 2 — Build the two frontends (required, once)

The built UI files are deliberately **not** stored in git (the `frontend/dist/` and `central/public` build outputs are ignored), so a fresh clone has no UI yet — skipping this step gives you a 403/404 page instead of the apps.

```bash
cd frontend && npm install && npm run build
cd ../central/frontend && npm install && npm run build
```

The central build automatically copies its output into the Apache docroot — that's expected.

## Step 3 — Start the stack

```bash
cd ../..          # back to the repo root (the folder with compose.yaml)
docker compose up -d
```

First run takes a few minutes: it builds the PHP image, pulls MariaDB, creates **both** databases, and starts three containers. Check:

```bash
docker compose ps     # all three should say "Up" / "healthy"
```

## Step 4 — Verify and log in

```bash
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/    # expect: 200
curl -s http://localhost:8081/health                                # expect: {"status":"ok"}
```

Then open:

1. **http://localhost:8080** → log in `owner` / `secret` — the retailer POS, inventory, CRM. First visit creates the tables and demo data automatically.
2. **http://localhost:8081** → log in `admin` / `secret` — the company dashboard with seeded demo shops.
3. In the retailer, click **Sync to Central** in the header, then open the central's **Sync Events** / **Dashboard** to see the data flow.

---

## Everyday commands

| Task | Command |
|---|---|
| Start | `docker compose up -d` |
| Stop (keeps all data) | `docker compose down` |
| Full reset (wipes DB, re-seeds on next start) | `docker compose down -v` |
| Status | `docker compose ps` |
| Logs | `docker compose logs -f php central` |
| Rebuild a frontend after UI changes | `cd frontend && npm run build` (or `cd central/frontend && npm run build`) |
| Rebuild the PHP image after backend changes | `docker compose up -d --build` |

## Optional — run the test suites

```bash
# Backend tests (PHPUnit runs inside the containers; first run installs dev deps)
docker compose exec php sh -c "cd backend && composer install"
docker compose exec php backend/vendor/bin/phpunit

docker compose exec central sh -c "cd central && composer install"
docker compose exec central central/vendor/bin/phpunit -c central/phpunit.xml

# Frontend unit tests (Vitest, on the host)
cd frontend && npm test -- --run
cd ../central/frontend && npm test -- --run

# End-to-end tests (Playwright — starts its own dev servers; stack must be up)
cd ../../frontend
npx playwright install chromium     # once, downloads the test browser
npx playwright test
```

## Optional — frontend dev mode (live reload)

```bash
cd frontend && npm run dev          # retailer UI on http://localhost:5173
cd central/frontend && npm run dev  # central UI on http://localhost:5174
```

Both dev servers proxy API calls to 8080/8081, so the stack must be running.

---

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `docker: command not found` or `error during connect` | Docker Desktop isn't running — start it and wait for the tray icon. |
| `port is already allocated` | Something else owns 8080/8081/3306. Find it: `netstat -ano \| findstr :8080`, stop that program, retry. |
| **403** at `localhost:8080/` or **JSON 404** at `localhost:8081/` | The frontend wasn't built — run Step 2, then reload. |
| Central login returns **500** | Check `docker compose logs central`. On a *fresh* install this means the database didn't initialize — `docker compose down -v` and start over (Step 3). |
| `invalid mode: z` / mount error from compose | Windows has no SELinux — delete the `:z` at the end of the two `- .:/var/www/html:z` lines in `compose.yaml`. |
| Apache errors like `Invalid command` in logs | Line-ending (CRLF) damage — make sure you cloned from GitHub (the repo's `.gitattributes` prevents this); re-clone if you edited files with Windows Notepad. |
| Changed UI code but the page looks old | Rebuild that frontend (Step 2 command) — the containers serve the *built* files. |
| Want a clean slate | `docker compose down -v`, then `docker compose up -d` — everything re-seeds itself. |

---

## Where to read next

1. `docs/design/krushi-kendra-design.md` — retailer architecture and sync contract
2. `docs/superpowers/specs/2026-12-23-central-erp-design.md` — central ERP design
3. `docs/superpowers/plans/` — the implementation plans (task-by-task build history)
4. `docs/antigravity-windows-setup-prompt.md` — **if you want Antigravity to do all of the above for you**, copy that prompt block and paste it as your first message to Antigravity in this repo.

# Antigravity Prompt — Windows Setup & Run (Handoff)

Copy the block below into Antigravity as your first message **inside the cloned repo folder** on the Windows machine. It makes Antigravity read the handoff, set everything up, and prove it runs.

## Prompt (copy-paste)

```text
Set up and run the Krushi Kendra project on this Windows machine, end to end,
and prove it works with real command output.

FIRST, read these files completely — they are the source of truth:
1. HANDOFF.md (the full step-by-step Windows setup guide — follow it)
2. compose.yaml (3 services: mariadb, php=retailer on 8080, central on 8081;
   note the db-init/ mount that creates both databases on first run)
3. frontend/package.json and central/frontend/package.json (build scripts)
4. frontend/playwright.config.ts (E2E auto-starts dev servers on 5173/5174)

Then execute the handoff steps IN ORDER and verify each one before moving on.
Commands below are Git Bash style (&& works in Git Bash and cmd; in PowerShell
use ; instead). Adapt as needed for the shell you run in.

STEP 0 — Prerequisites. Check `git --version`, `docker --version`,
`docker compose version`, `node --version`, `npm --version`. If any is
missing, try installing it with winget (e.g. `winget install Git.Git`,
`winget install Docker.DockerDesktop`, `winget install OpenJS.NodeJS.LTS`);
if winget can't do it, STOP and tell me exactly which tool to install and
from which URL. Confirm the Docker Desktop engine is actually running
(`docker info` succeeds) — not just installed.

STEP 1 — Code. If this workspace is not yet a checkout of
https://github.com/vishalrajbhar09/Krushi-Kendra.git, clone it. Verify .gitattributes
exists (it protects Apache config files from Windows CRLF corruption).

STEP 2 — Build BOTH frontends (required; the built UI is not in git):
  cd frontend && npm install && npm run build
  cd ../central/frontend && npm install && npm run build
The central build must print "copied dist -> .../central/public" (its output
is copied into the Apache docroot by scripts/copy-to-public.mjs).

STEP 3 — Start the stack: `docker compose up -d` from the repo root, then
`docker compose ps` until mariadb shows healthy and all three containers are
Up. First run builds the PHP image — allow several minutes.

STEP 4 — Verify with REAL OUTPUT (capture each):
  curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/        -> 200
  curl -s http://localhost:8081/health                                   -> {"status":"ok"}
  curl -s -X POST http://localhost:8080/v1/auth/login -H "Content-Type:
    application/json" -d "{\"username\":\"owner\",\"password\":\"secret\"}"
    -> JSON containing a token
  curl -s -X POST http://localhost:8081/v1/auth/login -H "Content-Type:
    application/json" -d "{\"username\":\"admin\",\"password\":\"secret\"}"
    -> JSON containing a token
  docker compose exec mariadb mariadb -uroot -proot_pass -e "SHOW DATABASES;"
    -> must list BOTH krushi_kendra AND krushi_central

STEP 5 — Run the test suites as proof (all must pass):
  docker compose exec php sh -c "cd backend && composer install"
  docker compose exec php backend/vendor/bin/phpunit
  docker compose exec central sh -c "cd central && composer install"
  docker compose exec central central/vendor/bin/phpunit -c central/phpunit.xml
  cd frontend && npm test -- --run
  cd ../central/frontend && npm test -- --run
  cd ../../frontend && npx playwright install chromium && npx playwright test

Rules:
- This is a SETUP task, not a feature task: do not write product code or
  refactor anything. If something fails, first re-read HANDOFF.md's
  Troubleshooting table — the known traps are: UI 403/404 (frontends not
  built), central 500 (database missing — docker compose down -v and
  restart), port already allocated (find and stop the conflicting program),
  "invalid mode: z" (delete the two :z suffixes in compose.yaml — Windows
  has no SELinux).
- Only if a fix is genuinely required, make the MINIMAL change, re-run the
  failed check, and report the change explicitly with its file and line.
- Never weaken or delete a test to make things pass.
- Do not run `docker compose down -v` (it wipes demo data) unless I ask.
- Run commands from the repo root; keep the folder path free of unusual
  characters.

When everything passes, report a table: Check | Command | Result (with the
actual output line), plus any fixes you made (ideally none). If you cannot
get something working after using the troubleshooting table, stop and
report exactly where it fails with the full error output — do not claim
success without having run each verification command.
```

## What this pins

| Concern | Pin |
|---|---|
| Source of truth | `HANDOFF.md` is read first and followed |
| Order | prereqs → code → build UIs → compose up → verify → tests |
| Fresh-install trap | `SHOW DATABASES` must list **both** databases (proves `db-init/` ran) |
| Proof standard | every check shown with its real output; no success claims without running commands |
| Scope | setup only — minimal fixes, reported explicitly; tests never weakened |
| Data safety | no `down -v` unless asked |

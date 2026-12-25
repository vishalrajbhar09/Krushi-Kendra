import { defineConfig } from '@playwright/test';
import { existsSync } from 'node:fs';

// Prefer the system Chrome when present (Linux CI/dev boxes); everywhere else
// fall back to Playwright's bundled browser (npx playwright install chromium).
const systemChrome = '/usr/bin/google-chrome';

export default defineConfig({
  testDir: './e2e',
  workers: 1,
  timeout: 60_000,
  retries: 0,
  use: {
    baseURL: 'http://127.0.0.1:5173',
    headless: true,
    launchOptions: existsSync(systemChrome)
      ? { executablePath: systemChrome }
      : {},
  },
  webServer: [
    {
      command: 'npm run dev -- --host 127.0.0.1 --port 5173',
      url: 'http://127.0.0.1:5173',
      reuseExistingServer: true,
      timeout: 30_000,
    },
    {
      command: 'npm --prefix ../central/frontend run dev -- --host 127.0.0.1 --port 5174',
      url: 'http://127.0.0.1:5174',
      reuseExistingServer: true,
      timeout: 30_000,
    },
  ],
});

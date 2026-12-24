import { test, expect } from '@playwright/test';

const CENTRAL_API = 'http://127.0.0.1:8081';
const CENTRAL_UI = 'http://127.0.0.1:5174';

test('retailer bill -> browser Sync to Central -> idempotent Central dashboard & pages', async ({ page, request }) => {
  // 1. Reset Central demo DB via admin token first so shop_1 starts fresh pending
  const centralLogin = await request.post(`${CENTRAL_API}/v1/auth/login`, {
    data: { username: 'admin', password: 'secret' },
  });
  expect(centralLogin.ok()).toBeTruthy();
  const { token: centralAdminToken } = (await centralLogin.json()) as { token: string };

  const centralReset = await request.post(`${CENTRAL_API}/v1/auth/demo-reset`, {
    headers: { Authorization: `Bearer ${centralAdminToken}` },
    data: {},
  });
  expect(centralReset.ok()).toBeTruthy();

  // 2. Retailer login + demo-reset + bill creation
  await page.goto('/');
  await page.evaluate(() => localStorage.removeItem('kk_central_creds'));

  await page.getByLabel('Username').fill('owner');
  await page.getByLabel('Password').fill('secret');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.getByText('Today at the counter')).toBeVisible();

  await page.evaluate(async () => {
    const token = localStorage.getItem('kk_token');
    await fetch('/v1/auth/demo-reset', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
    });
  });

  await page.getByRole('button', { name: '+ New Bill' }).click();
  await expect(page.getByRole('heading', { name: 'POS Billing' })).toBeVisible();
  await page.getByRole('button', { name: /Urea 45 kg/i }).click();
  await page.getByRole('button', { name: /F9 · Save & Print/i }).click();
  await expect(page.getByText('GST TAX INVOICE · A4')).toBeVisible();
  await page.getByRole('dialog', { name: 'Invoice Print Preview' }).getByRole('button', { name: 'Close' }).click();

  // 3. Click Sync to Central in retailer Header
  const syncBtn = page.getByRole('button', { name: 'Sync to Central' });
  await syncBtn.click();
  await expect(page.getByText(/Synced \d+\/\d+ events to Central/i)).toBeVisible();

  // Second click finds 0 pending events (outbox acked)
  await syncBtn.click();
  await expect(page.getByText(/Central already up to date/i)).toBeVisible();

  // 4. Open Central Console UI and verify aggregated telemetry + pages
  await page.goto(CENTRAL_UI);
  await expect(page.getByText('COMPANY CENTRAL · MULTI-BRAND NETWORK')).toBeVisible();

  await page.getByLabel('Username').fill('admin');
  await page.getByLabel('Password').fill('secret');
  await page.getByRole('button', { name: 'Sign in' }).click();

  await expect(page.getByText('Company Network Pulse')).toBeVisible();
  // Active shops: 3 simulated + shop_1 = 4
  await expect(page.getByText(/bills across 4 active shops/i)).toBeVisible();
  await expect(page.getByText('Demo Agro Traders — Kanpur')).toBeVisible();

  // Navigate across remaining Central pages
  await page.getByRole('button', { name: 'Shops' }).click();
  await expect(page.getByRole('heading', { name: 'Network Shops' })).toBeVisible();
  await expect(page.getByText('SIMULATED').first()).toBeVisible();

  await page.getByRole('button', { name: 'Catalog & Schemes' }).click();
  await expect(page.getByText('Bayer Confidor 100 ml')).toBeVisible();
  await expect(page.getByText('SCHEME ACTIVE').first()).toBeVisible();

  await page.getByRole('button', { name: 'Distributors' }).click();
  await expect(page.getByText('Krushi Central Nashik Depot')).toBeVisible();

  await page.getByRole('button', { name: 'Sync Events' }).click();
  await expect(page.getByRole('heading', { name: 'Conflict Journal', exact: true })).toBeVisible();

  await page.getByRole('button', { name: 'Future' }).click();
  await page.getByRole('button', { name: 'Test 501 Contract' }).click();
  await expect(page.getByText(/"code": "not_implemented"/)).toBeVisible();
});

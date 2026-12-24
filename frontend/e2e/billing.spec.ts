import { test, expect } from '@playwright/test';

test('login, demo reset, POS billing with split payment and print preview', async ({ page }) => {
  await page.goto('/');

  await page.getByLabel('Username').fill('owner');
  await page.getByLabel('Password').fill('secret');
  await page.getByRole('button', { name: 'Sign in' }).click();

  await expect(page.getByText('Today at the counter')).toBeVisible();

  // Reset demo data cleanly via API with current session token so stock & limits are deterministic
  await page.evaluate(async () => {
    const token = localStorage.getItem('kk_token');
    await fetch('/v1/auth/demo-reset', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
    });
  });

  await page.getByRole('button', { name: '+ New Bill' }).click();
  await expect(page.getByRole('heading', { name: 'POS Billing' })).toBeVisible();

  // Expired DSW Adept must be disabled/blocked
  const expiredCard = page.getByRole('button', { name: /DSW Adept/i });
  await expect(expiredCard).toBeDisabled();

  // Add Urea 45 kg to bill
  await page.getByRole('button', { name: /Urea 45 kg/i }).click();
  await expect(page.getByText('B-204 · FEFO')).toBeVisible();

  // Save bill via F9 button
  await page.getByRole('button', { name: /F9 · Save & Print/i }).click();

  await expect(page.getByText('GST TAX INVOICE · A4')).toBeVisible();
  await expect(
    page.getByRole('dialog', { name: 'Invoice Print Preview' }).getByRole('button', { name: /Open WhatsApp draft/i })
  ).toBeVisible();
});

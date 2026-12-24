import { test, expect } from '@playwright/test';

test('offline Cash/UPI billing queues locally and replays once on reconnect', async ({ page, context }) => {
  await page.goto('/');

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
  await expect(page.getByRole('button', { name: /Urea 45 kg/i })).toBeVisible();

  // Go offline
  await context.setOffline(true);
  await page.evaluate(() => window.dispatchEvent(new Event('offline')));

  await expect(page.getByText(/Offline Safe — Cash\/UPI only/i)).toBeVisible();
  await expect(page.getByLabel('Udhaar amount')).toBeDisabled();

  await page.getByRole('button', { name: /Urea 45 kg/i }).click();
  await page.getByRole('button', { name: /F9 · Save & Print/i }).click();

  await expect(page.getByText(/1 queued/i)).toBeVisible();

  // Come back online and sync
  await context.setOffline(false);
  await page.evaluate(() => window.dispatchEvent(new Event('online')));
  await page.getByRole('button', { name: /Retry sync/i }).click();

  await expect(page.getByText(/Synced 1 offline bill/i)).toBeVisible();
  await expect(page.getByText(/1 queued/i)).toHaveCount(0);
});

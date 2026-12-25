import { test, expect } from '@playwright/test';

test('farmer logs in, sees dashboard, bills, schemes, logs out', async ({ page, request }) => {
  // Ensure deterministic demo state (including Sita Devi's ₹2,400 balance and active farmer schemes)
  const ownerLogin = await request.post('http://127.0.0.1:8080/v1/auth/login', {
    data: { username: 'owner', password: 'secret' },
  });
  expect(ownerLogin.ok()).toBeTruthy();
  const { token } = (await ownerLogin.json()) as { token: string };
  const reset = await request.post('http://127.0.0.1:8080/v1/auth/demo-reset', {
    headers: { Authorization: `Bearer ${token}` },
  });
  expect(reset.ok()).toBeTruthy();

  await page.goto('/');
  await page.getByRole('button', { name: 'Farmer' }).click();
  await page.getByLabel(/mobile/i).fill('9811122334');
  await page.getByLabel(/pin/i).fill('1234');
  await page.getByRole('button', { name: /sign in|login/i }).click();

  await expect(page.getByText(/2,400|2400/).first()).toBeVisible();
  await page.getByRole('button', { name: /my bills/i }).click();
  await expect(page.getByRole('heading', { name: /my bills/i })).toBeVisible();

  await page.getByRole('button', { name: /schemes/i }).click();
  await expect(page.getByText(/kisan combo/i).first()).toBeVisible();

  await page.getByRole('button', { name: /logout/i }).click();
  await expect(page.getByText(/welcome back|shop login/i).first()).toBeVisible();
});

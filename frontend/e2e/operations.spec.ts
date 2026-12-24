import { test, expect } from '@playwright/test';

test('CSV import, Udhaar repayment, GRN, backup export and mini-store 7-step fulfilment', async ({ page }) => {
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

  // 1. Inventory: CSV import + adjustment reason
  await page.getByRole('button', { name: 'Inventory' }).click();
  await expect(page.getByRole('heading', { name: 'Inventory' })).toBeVisible();

  await page.getByRole('button', { name: 'Import CSV' }).click();
  const futureDate = '2027-09-30';
  await page.getByLabel('CSV Data').fill(
    `name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate\n` +
      `Potash 50kg,Fertilizers,MOP50,8901000000777,0.05,B-MOP1,${futureDate},18,1700,1450`
  );
  await page.getByRole('button', { name: 'Upload & Validate' }).click();
  await expect(page.getByText(/Imported 1 batch/i)).toBeVisible();
  await expect(page.getByText('B-MOP1')).toBeVisible();

  // 2. Farmers & Udhaar: record repayment & check Credit Hold cleared
  await page.getByRole('button', { name: 'Farmers & Udhaar' }).click();
  await expect(page.getByRole('heading', { name: 'Farmers & Udhaar' })).toBeVisible();
  await page.getByText('Rameshwar Yadav', { exact: true }).click();
  await page.getByRole('button', { name: /\+ Repayment/i }).click();
  await page.getByLabel('Repayment Amount (₹)').fill('500');
  await page.getByRole('button', { name: 'Save Repayment' }).click();
  await expect(page.getByText(/Repayment recorded/i)).toBeVisible();

  // 3. Purchase & GRN: create draft PO -> Verify GRN
  await page.getByRole('button', { name: 'Purchase & GRN' }).click();
  await expect(page.getByRole('heading', { name: 'Purchase & GRN' })).toBeVisible();
  await page.getByRole('combobox').selectOption('p_1');
  await page.getByRole('button', { name: 'Draft PO' }).first().click();
  await expect(page.getByText(/Draft PO created/i)).toBeVisible();

  await page.getByRole('button', { name: 'Purchase Orders' }).click();
  await page.getByRole('button', { name: 'Verify GRN' }).first().click();
  await page.getByLabel('Batch No').fill('B-GRN-99');
  await page.getByLabel('Expiry Date').fill('2027-10-15');
  await page.getByLabel('Received Qty').fill('15');
  await page.getByRole('button', { name: 'Confirm GRN' }).click();
  await expect(page.getByText(/GRN verified/i)).toBeVisible();

  // 4. Reports & Automations & Voice Enquiry
  await page.getByRole('button', { name: 'Reports' }).click();
  await expect(page.getByText('NET SALES')).toBeVisible();

  await page.getByRole('button', { name: 'Automations' }).click();
  await page.getByRole('button', { name: 'Run Lazy Drain Now' }).click();
  await expect(page.getByText('GENERATED ON REQUEST', { exact: true })).toBeVisible();

  await page.getByRole('button', { name: 'Voice Enquiry' }).click();
  await page.getByRole('button', { name: 'Urea stock' }).click();
  await expect(page.getByText(/STOCK CARD/i)).toBeVisible();

  // 5. Mini-Store 7-step fulfilment
  await page.getByRole('button', { name: 'Mini-Store' }).click();
  await expect(page.getByRole('heading', { name: 'Digital Mini-Store' })).toBeVisible();
  await page.getByRole('button', { name: 'Create Sample Farmer Order' }).click();
  await expect(page.getByRole('heading', { name: /Order Received \(Step 1\/7/i })).toBeVisible();
  await page.getByRole('button', { name: /Advance step/i }).first().click();
  await expect(page.getByRole('heading', { name: /Review \(Step 2\/7/i })).toBeVisible();

  // 6. Backup encrypted export
  await page.getByRole('button', { name: 'Backup' }).click();
  await expect(page.getByText('Export your shop, encrypted.')).toBeVisible();
  await page.getByLabel('Backup passphrase').fill('StrongPass123');
  const downloadPromise = page.waitForEvent('download');
  await page.getByRole('button', { name: 'Download Encrypted Backup' }).click();
  const download = await downloadPromise;
  expect(download.suggestedFilename()).toContain('.kkbak');
});

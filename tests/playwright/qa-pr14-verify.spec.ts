import { test, expect } from '@playwright/test';

const BASE_URL = 'http://127.0.0.1:8009';
test.use({ storageState: { cookies: [], origins: [] } });

test('PR #14 Live UI Verification (Read-Only)', async ({ page }) => {
  test.setTimeout(90000);

  // 1. Login Owner & cek Topbar title pada halaman yang memakai @section('title')
  await page.goto(`${BASE_URL}/dev-login?role=Owner`, { timeout: 45000 });
  await page.waitForURL('**/dashboard', { timeout: 45000 });

  await page.goto(`${BASE_URL}/pengaturan/peran`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const topbarText = await page.locator('header nav[aria-label="Breadcrumb"]').innerText();
  expect(topbarText).not.toContain('Beranda');
  expect(topbarText).toContain('Peran');

  // 2. Cek PO create: Owner melihat "Simpan & Setujui Langsung"
  await page.goto(`${BASE_URL}/pembelian/po/create`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  await expect(page.locator('button[value="save_and_approve"]')).toBeVisible();

  // 3. Cek Penyesuaian Stok create: input unit_cost punya step="any"
  await page.goto(`${BASE_URL}/gudang/penyesuaian/create`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const stepAttr = await page.locator('input[name*="[unit_cost]"]').first().getAttribute('step');
  expect(stepAttr).toBe('any');

  // 4. Cek Siapkan & Kirim: pill gudang tidak ganda "Gudang Gudang..."
  await page.goto(`${BASE_URL}/gudang/kiriman`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const pill = await page.locator('span.inline-flex.items-center').filter({ hasText: /Gudang/i }).first().innerText();
  expect(pill).not.toMatch(/Gudang\s+Gudang/i);
});

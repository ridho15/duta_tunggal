import { test, expect } from '@playwright/test';
import path from 'path';

const SCREENSHOT_DIR = 'C:/Users/ralam/.gemini/antigravity/brain/fa80b9da-259a-45a7-8f1e-c487a82b1211/screenshots';
const BASE_URL = 'http://127.0.0.1:8009';

test.describe('QA Evidence Update bb709d71 (29 Nov 2026)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto(`${BASE_URL}/dev-login?role=Owner`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForURL('**/dashboard', { timeout: 20000 });
  });

  test('01. Form Buat SO tidak lagi memiliki kolom Ongkos Kirim (/penjualan/so/create)', async ({ page }) => {
    await page.goto(`${BASE_URL}/penjualan/so/create`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');

    await expect(page.locator('#shippingCostDisplay')).toHaveCount(0);
    await expect(page.locator('#summaryOngkir')).toHaveCount(0);

    // Scroll ke bagian bawah form (Mata Uang & Ringkasan Total) agar terlihat bahwa kolom ongkir sudah tidak ada
    const summaryTotal = page.locator('#summaryTotal');
    if (await summaryTotal.isVisible()) {
      await summaryTotal.scrollIntoViewIfNeeded();
    }

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'bb709d71_01_so_create_no_ongkir.png'),
      fullPage: true,
    });
  });

  test('02. Detail SO baru tanpa ongkir tidak menampilkan baris Ongkos kirim (/penjualan/so/3)', async ({ page }) => {
    await page.goto(`${BASE_URL}/penjualan/so/3`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).not.toContainText('Ongkos kirim (SO lama)');

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'bb709d71_02_so_show_no_ongkir.png'),
      fullPage: true,
    });
  });
});

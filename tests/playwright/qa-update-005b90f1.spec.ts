import { test, expect } from '@playwright/test';
import path from 'path';

const SCREENSHOT_DIR = 'C:/Users/ralam/.gemini/antigravity/brain/fa80b9da-259a-45a7-8f1e-c487a82b1211/screenshots';
const BASE_URL = 'http://127.0.0.1:8009';

test.describe('QA Evidence Update 005b90f1 (29 Nov 2026)', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto(`${BASE_URL}/dev-login?role=Owner`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForURL('**/dashboard', { timeout: 20000 });
  });

  test('01. Daftar Biaya Landed Cost (/pembelian/biaya-landed-cost)', async ({ page }) => {
    await page.goto(`${BASE_URL}/pembelian/biaya-landed-cost`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/Landed Cost|Biaya/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_01_landed_cost_index.png'),
      fullPage: false,
    });
  });

  test('02. Form Buat Biaya Landed Cost (/pembelian/biaya-landed-cost/buat)', async ({ page }) => {
    await page.goto(`${BASE_URL}/pembelian/biaya-landed-cost/buat`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/Landed Cost|Penerimaan/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_02_landed_cost_create_form.png'),
      fullPage: false,
    });
  });

  test('03. Form Pembayaran Vendor dengan Potongan PPh 23 (/pembelian/pembayaran/create)', async ({ page }) => {
    await page.goto(`${BASE_URL}/pembelian/pembayaran/create`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/PPh|Pembayaran/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_03_vendor_payment_pph23_form.png'),
      fullPage: false,
    });
  });

  test('04. Form Invoice Penjualan dengan Ongkir DPP + PPN (/penjualan/invoice/create)', async ({ page }) => {
    await page.goto(`${BASE_URL}/penjualan/invoice/create`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/Ongkir|Invoice/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_04_sales_invoice_ongkir_dpp_form.png'),
      fullPage: false,
    });
  });
});

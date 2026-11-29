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

  test('02. Form Buat Biaya Landed Cost dengan GR Terpilih (/pembelian/biaya-landed-cost/buat?receipt_id=1)', async ({ page }) => {
    await page.goto(`${BASE_URL}/pembelian/biaya-landed-cost/buat?receipt_id=1`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/Landed Cost|Rincian|Proporsi|Barang/i);

    // Scroll agar tabel pembagian biaya & rincian biaya terlihat jelas
    const detailHeading = page.locator('text=/Pembagian|Rincian biaya|Barang/i').first();
    if (await detailHeading.isVisible()) {
      await detailHeading.scrollIntoViewIfNeeded();
    }

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_02_landed_cost_create_form.png'),
      fullPage: true,
    });
  });

  test('03. Form Pembayaran Vendor dengan Tagihan & Potongan PPh 23 (/pembelian/pembayaran/create?supplier_id=23)', async ({ page }) => {
    await page.goto(`${BASE_URL}/pembelian/pembayaran/create?supplier_id=23`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');

    // Clear Cabang Operasional filter jika ada agar tagihan lintas cabang / cabang_id NULL tampil
    const clearCabang = page.locator('button[title="Hapus pilihan"], [aria-label="Hapus"], svg').filter({ hasText: '' });
    const cabangClearBtn = page.locator('div:has-text("CABANG OPERASIONAL") button').first();
    if (await cabangClearBtn.isVisible()) {
      await cabangClearBtn.click().catch(() => {});
    }
    await page.waitForTimeout(1500);

    const pphText = page.locator('text=/PPh 23|PPh/i').first();
    if (await pphText.isVisible()) {
      await pphText.scrollIntoViewIfNeeded();
    }

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_03_vendor_payment_pph23_form.png'),
      fullPage: true,
    });
  });

  test('04. Detail Faktur Penjualan dengan Ringkasan Ongkir / DPP + PPN (/penjualan/invoice/3)', async ({ page }) => {
    await page.goto(`${BASE_URL}/penjualan/invoice/3`, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/Faktur|Invoice|DPP|PPN|FIN-INV-AR-003/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, 'upd29_04_sales_invoice_ongkir_dpp_form.png'),
      fullPage: true,
    });
  });
});

import { test, expect } from '@playwright/test';
import path from 'path';
import fs from 'fs';

const BASE_URL = 'http://localhost:8009';
const SCREENSHOT_DIR = 'C:/Users/ralam/.gemini/antigravity/brain/e6bfc1d4-77fd-4478-8d98-80e62b5fbf61/screenshots';

test.describe('UAT Refund Titip Dana Customer (Lokal)', () => {
  test.beforeAll(() => {
    fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
  });

  test('E2E: Skenario 2 (500k) & Skenario 3 (1jt) dengan approval dan sinkronisasi GL', async ({ page }) => {
    test.setTimeout(90000);
    await page.setViewportSize({ width: 1440, height: 900 });
    const consoleErrors: string[] = [];
    page.on('console', msg => { if (msg.type() === 'error') consoleErrors.push(msg.text()); });

    // 1. Login sebagai Kasir, buka tab Titip Dana filter PT Uji Refund
    await page.goto(`${BASE_URL}/dev-login?role=Kasir`, { waitUntil: 'domcontentloaded' });
    await page.waitForURL('**/dashboard', { timeout: 20000 });
    await page.goto(`${BASE_URL}/penjualan/terima-pembayaran?tab=titip&q=DEP-UAT-RFD`, { waitUntil: 'networkidle' });
    await expect(page.locator('body')).toContainText('DEP-UAT-RFD-SC2');
    await expect(page.locator('body')).toContainText('DEP-UAT-RFD-SC3');

    // Klik "Ajukan refund" pada SC2 (sisa Rp 500.000)
    const rowSc2 = page.locator('tr', { hasText: 'DEP-UAT-RFD-SC2' });
    await rowSc2.getByRole('button', { name: 'Ajukan refund' }).click();
    await expect(page.locator('#dep-refund-title')).toContainText('Ajukan Refund DEP-UAT-RFD-SC2');

    // Pilih Bank Panin di dropdown
    const paninOpt = page.locator('#dep-refund-coa option', { hasText: /PANIN/i }).first();
    const paninVal = await paninOpt.getAttribute('value');
    expect(paninVal).toBeTruthy();
    await page.locator('#dep-refund-coa').selectOption(paninVal!);
    await page.locator('#dep-refund-ref').fill('TRF-PANIN-UAT-500K');
    await page.locator('#dep-refund-reason').fill('Sisa 500rb dikembalikan ke customer lewat Bank Panin');

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, '01_titip_dana_modal_refund.png'),
      fullPage: false,
    });

    // Submit pengajuan refund SC2 sebagai Kasir
    await page.getByRole('button', { name: 'Kirim Pengajuan Refund' }).click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('Diajukan refund RFD-');

    // 2. Login sebagai Finance Manager -> lihat status pending & tombol Setujui refund
    await page.goto(`${BASE_URL}/dev-login?role=Finance%20Manager`, { waitUntil: 'domcontentloaded' });
    await page.waitForURL('**/dashboard', { timeout: 20000 });
    await page.goto(`${BASE_URL}/penjualan/terima-pembayaran?tab=titip&q=DEP-UAT-RFD`, { waitUntil: 'networkidle' });
    await expect(page.locator('body')).toContainText('Diajukan refund RFD-');
    await expect(page.getByRole('button', { name: 'Setujui refund' })).toBeVisible();

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, '02_titip_dana_pending_finance.png'),
      fullPage: true,
    });

    // Buka modal konfirmasi Setujui refund
    await page.getByRole('button', { name: 'Setujui refund' }).click();
    await expect(page.locator('#dep-refund-approve-title')).toContainText('Setujui Refund RFD-');
    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, '03_titip_dana_approve_modal.png'),
      fullPage: false,
    });

    // Setujui refund SC2 (500k via Bank Panin)
    await page.getByRole('button', { name: 'Setujui & Jurnal Refund' }).click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('tr', { hasText: 'DEP-UAT-RFD-SC2' })).toContainText('Refund RFD-');
    await expect(page.locator('tr', { hasText: 'DEP-UAT-RFD-SC2' })).toContainText('Rp 0');

    // 3. Finance Manager langsung memproses refund penuh SC3 (1jt via Bank Panin)
    const rowSc3 = page.locator('tr', { hasText: 'DEP-UAT-RFD-SC3' });
    await rowSc3.getByRole('button', { name: 'Kembalikan dana' }).click();
    await expect(page.locator('#dep-refund-title')).toContainText('Kembalikan Dana DEP-UAT-RFD-SC3');
    await page.locator('#dep-refund-coa').selectOption(paninVal!);
    await page.locator('#dep-refund-ref').fill('TRF-PANIN-UAT-1JT');
    await page.locator('#dep-refund-reason').fill('Customer minta pengembalian penuh 1jt lewat Bank Panin');
    await page.getByRole('button', { name: 'Proses & Jurnal Refund' }).click();
    await page.waitForLoadState('networkidle');

    // Verifikasi hasil akhir SC2 dan SC3 keduanya Sisa Rp 0 + tampil riwayat Refund
    await expect(page.locator('tr', { hasText: 'DEP-UAT-RFD-SC2' })).toContainText('Rp 0');
    await expect(page.locator('tr', { hasText: 'DEP-UAT-RFD-SC3' })).toContainText('Rp 0');
    await expect(page.locator('tr', { hasText: 'DEP-UAT-RFD-SC3' })).toContainText('PANIN');

    // Ambil nomor RFD pertama untuk dicek di Buku Besar & Jurnal
    const rfdText = await page.locator('tr', { hasText: 'DEP-UAT-RFD-SC2' }).innerText();
    const rfdMatch = rfdText.match(/RFD-\d{8}-\d{3}/);
    expect(rfdMatch).toBeTruthy();
    const rfdNumber = rfdMatch![0];

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, '04_titip_dana_after_approved_closed.png'),
      fullPage: true,
    });

    // 4. Buka Buku Besar & Jurnal dan filter RFD-* untuk buktikan Seimbang + Dr 2160.04 / Cr Bank Panin
    await page.goto(`${BASE_URL}/keuangan/jurnal?q=${rfdNumber}`, { waitUntil: 'networkidle' });
    await expect(page.locator('body')).toContainText(rfdNumber);
    await expect(page.locator('body')).toContainText('Balanced');
    // Klik buka rincian voucher
    const expandBtn = page.getByRole('button', { name: /Buka Semua Rincian/i });
    if (await expandBtn.isVisible()) {
      await expandBtn.click();
      await page.waitForTimeout(400);
    }
    await expect(page.locator('body')).toContainText('2160.04');
    await expect(page.locator('body')).toContainText(/PANIN/i);

    await page.screenshot({
      path: path.join(SCREENSHOT_DIR, '05_buku_besar_jurnal_rfd_balanced.png'),
      fullPage: true,
    });

    expect(consoleErrors).toEqual([]);
  });
});

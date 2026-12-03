import { test, expect } from '@playwright/test';

const BASE_URL = 'http://127.0.0.1:8009';
test.use({ storageState: { cookies: [], origins: [] } });

test.describe('PR #14 Live UI & RBAC Audit Verification', () => {
  test('Verify topbar title, PO self-approve button, Kiriman pill, StockAdjustment step=any, and SO Approve RBAC', async ({ page }) => {
    test.setTimeout(120000);

    // 1. Login as Owner
    await page.goto(`${BASE_URL}/dev-login?role=Owner`, { timeout: 45000 });
    await page.waitForURL('**/dashboard', { timeout: 45000 });

    // Topbar title on /pengaturan/peran should not be "Beranda"
    await page.goto(`${BASE_URL}/pengaturan/peran`, { timeout: 45000 });
    await page.waitForLoadState('networkidle');
    const breadcrumbText = await page.locator('header nav[aria-label="Breadcrumb"]').innerText();
    expect(breadcrumbText).toContain('Peran');
    expect(breadcrumbText).not.toContain('Beranda');

    // PO Create: Owner sees "Simpan & Setujui Langsung"
    await page.goto(`${BASE_URL}/pembelian/po/create`, { timeout: 45000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('button[value="save_and_approve"]')).toBeVisible();

    // Siapkan & Kirim: no double "Gudang Gudang"
    await page.goto(`${BASE_URL}/gudang/kiriman`, { timeout: 45000 });
    await page.waitForLoadState('networkidle');
    const bodyText = await page.locator('body').innerText();
    expect(bodyText).not.toMatch(/Gudang\s+Gudang/i);

    // Penyesuaian Stok: unit_cost input has step="any"
    await page.goto(`${BASE_URL}/gudang/penyesuaian/create`, { timeout: 45000 });
    await page.waitForLoadState('networkidle');
    const stepAttr = await page.locator('input[name*="[unit_cost]"]').first().getAttribute('step');
    expect(stepAttr).toBe('any');

    // 2. Login as Sales (non-approver) -> SO list should NOT show Approve link
    await page.goto(`${BASE_URL}/dev-login?role=Sales`, { timeout: 45000 });
    await page.waitForURL('**/dashboard', { timeout: 45000 });
    await page.goto(`${BASE_URL}/penjualan/so`, { timeout: 45000 });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('table tbody a:has-text("Approve")')).toHaveCount(0);
  });
});

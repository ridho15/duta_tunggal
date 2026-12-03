import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

const BASE_URL = 'http://127.0.0.1:8009';
const ROLE_ACCESS_DIR = path.resolve('docs/tutorial-screenshots/roles/01_owner/10_pengaturan/03_peran_dan_hak_akses');
const USER_ACCESS_DIR = path.resolve('docs/tutorial-screenshots/roles/01_owner/10_pengaturan/02_akses_per_pengguna');
const ROLES_DETAIL_DIR = path.join(ROLE_ACCESS_DIR, 'semua_role');
const PERM_SECTIONS_DIR = path.join(ROLE_ACCESS_DIR, 'semua_hak_akses_per_modul');

for (const dir of [ROLE_ACCESS_DIR, USER_ACCESS_DIR, ROLES_DETAIL_DIR, PERM_SECTIONS_DIR]) {
  fs.mkdirSync(dir, { recursive: true });
}

async function loginAs(page: Page, roleName: string) {
  await page.goto(`${BASE_URL}/dev-login?role=${encodeURIComponent(roleName)}`, { timeout: 45000 });
  await page.waitForURL('**/dashboard', { timeout: 45000 });
}

test.describe.serial('Tutorial Screenshots: Peran & Hak Akses Lengkap', () => {
  test.use({
    viewport: { width: 1440, height: 900 },
    storageState: { cookies: [], origins: [] },
  });
  test.setTimeout(180000);

  test('A. Daftar Peran, Pencarian, Duplikat (Gagal & Berhasil), dan Hapus', async ({ page }) => {
    await loginAs(page, 'Owner');

    // 1. Halaman daftar peran
    await page.goto(`${BASE_URL}/pengaturan/peran`);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('h1')).toContainText('Peran & Hak Akses');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01_index_daftar_peran.png'), fullPage: true });

    // 2. Pencarian peran ditemukan
    await page.fill('#role-search', 'Sales');
    await page.click('button:has-text("Cari")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('Sales Manager');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01b_index_cari_peran.png'), fullPage: false });

    // 3. Pencarian peran tidak ditemukan
    await page.fill('#role-search', 'RoleTidakAdaXYZ');
    await page.click('button:has-text("Cari")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('Tidak ada peran bernama');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01c_index_cari_kosong.png'), fullPage: false });

    // Kembali ke daftar penuh
    await page.goto(`${BASE_URL}/pengaturan/peran`);
    await page.waitForLoadState('networkidle');

    // 4. Buka modal duplikat pada baris Sales
    const salesRow = page.locator('tr', { hasText: /^Sales\b/ }).first();
    await salesRow.locator('button:has-text("Duplikat")').click();
    await page.waitForTimeout(250);
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01d_modal_duplikat_peran.png'), fullPage: false });

    // 5. Duplikat GAGAL (nama sudah dipakai: "Sales")
    const dupInput = page.locator('input[x-ref="dupName"]');
    await dupInput.fill('Sales');
    await page.locator('form[x-bind\\:action="dup.action"] button[type="submit"], div[x-show="dup.open"] button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('sudah dipakai');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01e_modal_duplikat_gagal.png'), fullPage: false });

    // 6. Duplikat BERHASIL ("Sales Tutorial Uji")
    const salesRow2 = page.locator('tr', { hasText: /^Sales\b/ }).first();
    await salesRow2.locator('button:has-text("Duplikat")').click();
    await page.waitForTimeout(250);
    await page.locator('input[x-ref="dupName"]').fill('Sales Tutorial Uji');
    await page.locator('div[x-show="dup.open"] button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('dibuat dari Sales');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01f_modal_duplikat_berhasil.png'), fullPage: false });

    // 7. Hapus peran uji hasil duplikat agar bersih
    await page.goto(`${BASE_URL}/pengaturan/peran?search=Sales+Tutorial+Uji`);
    await page.waitForLoadState('networkidle');
    const tempRow = page.locator('tr', { hasText: 'Sales Tutorial Uji' }).first();
    await tempRow.locator('button:has-text("Hapus")').click();
    await page.waitForTimeout(250);
    const confirmDeleteBtn = page.locator('button[type="submit"]:has-text("Hapus"), button[type="submit"]:has-text("Ya")').last();
    await confirmDeleteBtn.click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('dihapus');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '01g_hapus_peran_berhasil.png'), fullPage: false });
  });

  test('B. Tambah Peran Baru (Kosong, Template, Gagal & Berhasil) + Edit (Gagal & Berhasil)', async ({ page }) => {
    await loginAs(page, 'Owner');

    // 8. Form tambah peran kosong
    await page.goto(`${BASE_URL}/pengaturan/peran/create`);
    await page.waitForLoadState('networkidle');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '02_create_form_kosong.png'), fullPage: false });

    // 9. Pilih template Sales
    const salesOpt = await page.locator('#role-template option', { hasText: /^Sales$/ }).getAttribute('value');
    if (salesOpt) {
      await page.selectOption('#role-template', salesOpt);
      await page.waitForLoadState('networkidle');
    }
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '02b_create_dari_template.png'), fullPage: false });

    // 10. Submit Tambah Peran GAGAL (nama sudah ada: "Sales")
    await page.fill('#role-name', 'Sales');
    await page.click('button[type="submit"]:has-text("Buat peran")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('sudah dipakai');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '03_create_gagal_duplikat.png'), fullPage: false });

    // 11. Submit Tambah Peran BERHASIL ("Peran Uji Tutorial")
    await page.fill('#role-name', 'Peran Uji Tutorial');
    await page.fill('#role-desc', 'Peran sementara untuk verifikasi screenshot tutorial');
    await page.click('button[type="submit"]:has-text("Buat peran")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('berhasil dibuat');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '04_create_berhasil.png'), fullPage: false });

    const editUrl = page.url();

    // 12. Edit GAGAL (ubah nama menjadi "Sales" yang sudah dipakai)
    await page.fill('#role-name', 'Sales');
    await page.click('button[type="submit"]:has-text("Simpan akses peran")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('sudah dipakai');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '06a_edit_gagal.png'), fullPage: false });

    // 13. Edit BERHASIL (centang section + simpan)
    await page.goto(editUrl);
    await page.waitForLoadState('networkidle');
    await page.fill('#role-desc', 'Deskripsi diperbarui saat verifikasi');
    await page.locator('button:has-text("Centang semua")').nth(1).click();
    await page.click('button[type="submit"]:has-text("Simpan akses peran")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('tersimpan');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '06b_edit_berhasil.png'), fullPage: false });

    // 14. Riwayat perubahan akses di bawah halaman edit
    const historyHeading = page.locator('h2:has-text("Riwayat"), section:has-text("Riwayat")').first();
    if (await historyHeading.isVisible()) {
      await historyHeading.scrollIntoViewIfNeeded();
      await page.waitForTimeout(150);
    }
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '06d_riwayat_perubahan_peran.png'), fullPage: false });

    // Bersihkan Peran Uji Tutorial
    await page.goto(`${BASE_URL}/pengaturan/peran?search=Peran+Uji+Tutorial`);
    await page.waitForLoadState('networkidle');
    const row = page.locator('tr', { hasText: 'Peran Uji Tutorial' }).first();
    if (await row.count()) {
      await row.locator('button:has-text("Hapus")').click();
      await page.waitForTimeout(200);
      await page.locator('button[type="submit"]:has-text("Hapus"), button[type="submit"]:has-text("Ya")').last().click();
      await page.waitForLoadState('networkidle');
    }
  });

  test('C. Checklist Hak Akses / Permission Lengkap Per Modul (8 Modul) & Pencarian Checklist', async ({ page }) => {
    await loginAs(page, 'Owner');

    // Ambil ID Sales Manager untuk contoh checklist aktif lengkap (bukan locked)
    await page.goto(`${BASE_URL}/pengaturan/peran?search=Sales+Manager`);
    await page.waitForLoadState('networkidle');
    const href = await page.locator('a:has-text("Sales Manager")').first().getAttribute('href');
    expect(href).toBeTruthy();
    await page.goto(href!);
    await page.waitForLoadState('networkidle');

    // Full page overview seluruh checklist hak akses
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '05_checklist_fullpage.png'), fullPage: true });

    // Screenshot setiap modul hak akses dari awal sampai akhir
    const sections = [
      { id: 'sec-penjualan', file: '01_modul_penjualan.png' },
      { id: 'sec-gudang', file: '02_modul_gudang_dan_stok.png' },
      { id: 'sec-manufaktur', file: '03_modul_manufaktur.png' },
      { id: 'sec-pembelian', file: '04_modul_pembelian.png' },
      { id: 'sec-keuangan', file: '05_modul_keuangan.png' },
      { id: 'sec-laporan', file: '06_modul_pusat_laporan.png' },
      { id: 'sec-master', file: '07_modul_data_master.png' },
      { id: 'sec-pengaturan', file: '08_modul_pengaturan.png' },
    ];

    for (const sec of sections) {
      const el = page.locator(`#${sec.id}`);
      await expect(el).toBeVisible();
      await el.scrollIntoViewIfNeeded();
      await page.waitForTimeout(150);
      await el.screenshot({ path: path.join(PERM_SECTIONS_DIR, sec.file) });
    }

    // Pencarian tombol/halaman di checklist
    const searchBox = page.locator('input[placeholder*="invoice, kirim, approve"]');
    await searchBox.scrollIntoViewIfNeeded();
    await searchBox.fill('approve');
    await page.waitForTimeout(300);
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '05b_checklist_filter_pencarian.png'), fullPage: false });
  });

  test('D. Screenshot Detail Hak Akses Seluruh 20 Role di Sistem', async ({ page }) => {
    await loginAs(page, 'Owner');
    await page.goto(`${BASE_URL}/pengaturan/peran`);
    await page.waitForLoadState('networkidle');

    // Kumpulkan seluruh link peran dari tabel
    const roleLinks = await page.locator('table tbody tr td:first-child a').evaluateAll((els) =>
      els.map((a) => ({
        name: (a.textContent || '').trim(),
        href: (a as HTMLAnchorElement).href,
      }))
    );

    expect(roleLinks.length).toBeGreaterThanOrEqual(20);

    for (let i = 0; i < roleLinks.length; i++) {
      const { name, href } = roleLinks[i];
      const slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '');
      const idx = String(i + 1).padStart(2, '0');
      await page.goto(href);
      await page.waitForLoadState('networkidle');
      await expect(page.locator('h1')).toContainText(name);
      await page.screenshot({
        path: path.join(ROLES_DETAIL_DIR, `${idx}_${slug}.png`),
        fullPage: true,
      });
    }
  });

  test('E. Akses Khusus Per Pengguna (Gagal & Berhasil) + Pembatasan RBAC 403 Non-Owner', async ({ page }) => {
    await loginAs(page, 'Owner');

    // Cari user Sales dan Owner di daftar pengguna
    await page.goto(`${BASE_URL}/pengaturan/pengguna?search=sales@example.com`);
    await page.waitForLoadState('networkidle');
    const salesUserLink = await page.locator('a[href*="/akses"]').first().getAttribute('href');
    expect(salesUserLink).toBeTruthy();

    await page.goto(`${BASE_URL}/pengaturan/pengguna?search=owner@example.com`);
    await page.waitForLoadState('networkidle');
    const ownerUserLink = await page.locator('a[href*="/akses"]').first().getAttribute('href');
    expect(ownerUserLink).toBeTruthy();

    // 1. Halaman akses user Owner (Super Admin readonly)
    await page.goto(ownerUserLink!);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('akses selalu penuh');
    await page.screenshot({ path: path.join(USER_ACCESS_DIR, '02_akses_user_super_readonly.png'), fullPage: false });

    // 2. Halaman akses user Sales
    await page.goto(salesUserLink!);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('h1')).toContainText('Akses');
    await page.screenshot({ path: path.join(USER_ACCESS_DIR, '01_akses_user_index.png'), fullPage: false });

    // 3. Salin akses GAGAL (coba salin dari Owner ke user non-super)
    const ownerOpt = await page.locator('#source-user option', { hasText: /Owner/i }).first().getAttribute('value');
    if (ownerOpt) {
      await page.selectOption('#source-user', ownerOpt);
      await page.click('button:has-text("Salin dari user ini")');
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).toContainText('Owner / Super Admin');
      await page.screenshot({ path: path.join(USER_ACCESS_DIR, '03_salin_akses_gagal.png'), fullPage: false });
    }

    // 4. Simpan override akses user BERHASIL (+1 ditambah)
    const firstUnchecked = page.locator('#sec-penjualan input[type="checkbox"]:not(:checked)').first();
    if (await firstUnchecked.count()) {
      await firstUnchecked.check();
      await page.click('button[type="submit"]:has-text("Simpan akses")');
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).toContainText('tersimpan');
      await page.screenshot({ path: path.join(USER_ACCESS_DIR, '04_simpan_akses_berhasil.png'), fullPage: false });
    }

    // 5. Reset akses khusus user BERHASIL (kembalikan bersih)
    await page.click('button[type="submit"]:has-text("Hapus semua akses khusus")');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('dikembalikan sepenuhnya');
    await page.screenshot({ path: path.join(USER_ACCESS_DIR, '05_reset_akses_berhasil.png'), fullPage: false });

    // 6. RBAC 403 saat Admin mengakses /pengaturan/peran
    await loginAs(page, 'Admin');
    const resp = await page.goto(`${BASE_URL}/pengaturan/peran`);
    expect(resp?.status()).toBe(403);
    await expect(page.locator('body')).toContainText('hanya Owner / Super Admin');
    await page.screenshot({ path: path.join(ROLE_ACCESS_DIR, '08_rbac_403_non_owner.png'), fullPage: false });
  });
});

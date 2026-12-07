import { test, expect, Page } from '@playwright/test';
import fs from 'fs';
import path from 'path';

const BASE_URL = 'http://127.0.0.1:8009';
const OUT_DIR = path.resolve('docs/tutorial-screenshots/panduan_operasional_umum_duplicate');
fs.mkdirSync(OUT_DIR, { recursive: true });

test.use({ storageState: { cookies: [], origins: [] } });

async function loginAs(page: Page, roleName: string) {
  await page.goto(`${BASE_URL}/dev-login?role=${encodeURIComponent(roleName)}`, { timeout: 45000 });
  await page.waitForURL('**/dashboard', { timeout: 45000 });
}

async function addBanner(page: Page, title: string, lines: string[], tone: 'green' | 'amber' | 'red' = 'green') {
  await page.evaluate(({ title, lines, tone }) => {
    document.getElementById('__tut_banner')?.remove();
    const colors = {
      green: { bg: '#ecfdf5', border: '#15803d', badge: '#15803d', text: '#14532d' },
      amber: { bg: '#fffbeb', border: '#d97706', badge: '#b45309', text: '#78350f' },
      red: { bg: '#fef2f2', border: '#dc2626', badge: '#b91c1c', text: '#7f1d1d' },
    }[tone];

    const wrap = document.createElement('div');
    wrap.id = '__tut_banner';
    wrap.style.cssText = `
      position: fixed; top: 14px; right: 18px; z-index: 99999;
      max-width: 470px; background: ${colors.bg}; border: 2.5px solid ${colors.border};
      border-radius: 14px; padding: 12px 16px; box-shadow: 0 12px 30px rgba(0,0,0,0.18);
      font-family: ui-sans-serif, system-ui, sans-serif; color: ${colors.text};
    `;

    const h = document.createElement('div');
    h.style.cssText = `font-weight: 800; font-size: 13px; margin-bottom: 6px; display: flex; align-items: center; gap: 8px;`;
    const pill = document.createElement('span');
    pill.textContent = 'PANDUAN TUTORIAL';
    pill.style.cssText = `background: ${colors.badge}; color: #fff; font-size: 10px; padding: 2px 7px; border-radius: 999px; letter-spacing: 0.4px;`;
    const t = document.createElement('span');
    t.textContent = title;
    h.append(pill, t);
    wrap.appendChild(h);

    const ul = document.createElement('ul');
    ul.style.cssText = 'margin: 0; padding-left: 18px; font-size: 12px; line-height: 1.45;';
    for (const line of lines) {
      const li = document.createElement('li');
      li.textContent = line;
      li.style.marginBottom = '2px';
      ul.appendChild(li);
    }
    wrap.appendChild(ul);
    document.body.appendChild(wrap);
  }, { title, lines, tone });
}

async function highlightSelector(page: Page, selector: string, labelText: string) {
  await page.evaluate(({ selector, labelText }) => {
    document.querySelectorAll('.__tut_ring').forEach((e) => e.remove());
    const el = document.querySelector(selector) as HTMLElement | null;
    if (!el) return;
    el.style.outline = '3px solid #dc2626';
    el.style.outlineOffset = '3px';
    el.style.borderRadius = '10px';
    const rect = el.getBoundingClientRect();
    const tag = document.createElement('div');
    tag.className = '__tut_ring';
    tag.textContent = labelText;
    tag.style.cssText = `
      position: fixed; left: ${Math.max(8, rect.left)}px; top: ${Math.max(8, rect.top - 28)}px;
      z-index: 99998; background: #dc2626; color: #fff; font-weight: 800; font-size: 11px;
      padding: 3px 9px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.2);
      font-family: ui-sans-serif, system-ui, sans-serif;
    `;
    document.body.appendChild(tag);
  }, { selector, labelText });
}

async function clearAnnotations(page: Page) {
  await page.evaluate(() => {
    document.getElementById('__tut_banner')?.remove();
    document.querySelectorAll('.__tut_ring').forEach((e) => e.remove());
  });
}

// Daftar hak akses operasional standar ("umum")
const OPERATIONAL_KEYS = new Set<string>([
  // 1. Penjualan (operasional: tanpa approve/tolak, tanpa void/delete)
  'penjualan.quotations.view', 'penjualan.quotations.create', 'penjualan.quotations.update', 'penjualan.quotations.request_approve', 'penjualan.quotations.convert', 'penjualan.quotations.print',
  'penjualan.so.view', 'penjualan.so.create', 'penjualan.so.update', 'penjualan.so.complete',
  'penjualan.do.view', 'penjualan.do.create', 'penjualan.do.send', 'penjualan.do.print',
  'penjualan.sj.view', 'penjualan.sj.create', 'penjualan.sj.print',
  'penjualan.schedules.view', 'penjualan.schedules.create', 'penjualan.schedules.update', 'penjualan.schedules.process', 'penjualan.schedules.print',
  'penjualan.invoices.view', 'penjualan.invoices.create', 'penjualan.invoices.print',
  'penjualan.coretax.view', 'penjualan.coretax.download',
  'penjualan.receipts.view', 'penjualan.receipts.create', 'penjualan.receipts.print', 'penjualan.receipts.voucher',
  'penjualan.returns.view', 'penjualan.returns.create', 'penjualan.returns.process', 'penjualan.returns.print',
  'penjualan.credit-notes.view', 'penjualan.credit-notes.create', 'penjualan.credit-notes.print',
  'penjualan.laporan.view', 'penjualan.laporan.print',

  // 2. Gudang & Stok (operasional gudang: tanpa delete & tanpa approve/void sensitif)
  'gudang.kiriman.view', 'gudang.kiriman.process', 'gudang.kiriman.confirm', 'gudang.kiriman.retur',
  'gudang.retur-do.view',
  'gudang.penerimaan.view', 'gudang.penerimaan.create', 'gudang.penerimaan.update', 'gudang.penerimaan.confirm', 'gudang.penerimaan.print',
  'gudang.stok.view', 'gudang.stok.print',
  'gudang.transfer.view', 'gudang.transfer.create', 'gudang.transfer.update', 'gudang.transfer.ship', 'gudang.transfer.receive', 'gudang.transfer.print',
  'gudang.opname.view', 'gudang.opname.create', 'gudang.opname.process', 'gudang.opname.print',
  'gudang.adjustment.view', 'gudang.adjustment.create', 'gudang.adjustment.update',
  'gudang.laporan.view', 'gudang.laporan.print',

  // 3. Manufaktur (operasional produksi)
  'manufaktur.bom.view', 'manufaktur.bom.print',
  'manufaktur.spk.view', 'manufaktur.spk.create', 'manufaktur.spk.update', 'manufaktur.spk.start', 'manufaktur.spk.print',
  'manufaktur.material-issue.view', 'manufaktur.material-issue.create', 'manufaktur.material-issue.update', 'manufaktur.material-issue.complete', 'manufaktur.material-issue.print',
  'manufaktur.production.view', 'manufaktur.production.create', 'manufaktur.production.update', 'manufaktur.production.finish', 'manufaktur.production.print',
  'manufaktur.qc.view', 'manufaktur.qc.create', 'manufaktur.qc.process', 'manufaktur.qc.print',

  // 4. Pembelian (operasional: OR & PO buat/ubah, tanpa approve/posting/bayar hutang)
  'pembelian.or.view', 'pembelian.or.create', 'pembelian.or.update', 'pembelian.or.print',
  'pembelian.po.view', 'pembelian.po.create', 'pembelian.po.update', 'pembelian.po.print',
  'pembelian.returns.view', 'pembelian.returns.create', 'pembelian.returns.update', 'pembelian.returns.print',
  'pembelian.laporan.view', 'pembelian.laporan.print',

  // 5. Keuangan (operasional umum: hanya Permintaan Bayar)
  'keuangan.payment-request.view', 'keuangan.payment-request.create', 'keuangan.payment-request.update', 'keuangan.payment-request.print',

  // 6. Pusat Laporan (operasional: tanpa nilai HPP & laporan owner)
  'laporan.pusat.view',
  'laporan.penjualan-detail.view', 'laporan.penjualan-detail.print',
  'laporan.stok-terjual.view', 'laporan.stok-terjual.print',
  'laporan.cetak-produk.view', 'laporan.cetak-produk.print',

  // 7. Data Master (operasional terbatas: lihat & tambah customer)
  'master.products.view',
  'master.customers.view', 'master.customers.create',
  'master.gudang.view',
  'master.kategori.view',
  'master.satuan.view',
  'master.kendaraan.view',

  // 8. Pengaturan: kosong untuk operasional umum
]);

test('Panduan Operasional Umum & Cara Duplikat Peran (Annotated Browser Screenshots)', async ({ page }) => {
  test.setTimeout(180000);
  await page.setViewportSize({ width: 1440, height: 900 });
  await loginAs(page, 'Owner');

  // Bersihkan sisa peran uji jika ada
  await page.goto(`${BASE_URL}/pengaturan/peran?search=Operasional+Umum`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const leftover = page.locator('tbody tr').filter({ has: page.locator('td:first-child a', { hasText: /^Operasional Umum$/ }) });
  if (await leftover.count()) {
    await leftover.first().locator('button:has-text("Hapus")').click();
    await page.waitForTimeout(200);
    await page.locator('button[type="submit"]:has-text("Ya, hapus peran")').click();
    await page.waitForLoadState('networkidle');
  }

  // 1. Halaman Daftar Peran + Highlight tombol Duplikat pada baris Admin
  await page.goto(`${BASE_URL}/pengaturan/peran`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const adminRow = page.locator('tbody tr').filter({ has: page.locator('td:first-child a', { hasText: /^Admin$/ }) }).first();
  await adminRow.scrollIntoViewIfNeeded();
  await adminRow.locator('button:has-text("Duplikat")').evaluate((el) => el.setAttribute('data-tut-dup', '1'));
  await highlightSelector(page, '[data-tut-dup="1"]', '1. Klik Duplikat di sini');
  await addBanner(page, 'LANGKAH 1: PILIH PERAN SUMBER & KLIK DUPLIKAT', [
    'Buka menu Pengaturan -> Peran & Hak Akses.',
    'Peran Owner & Super Admin tidak bisa diduplikat (akses penuh pemilik).',
    'Klik tombol "Duplikat" pada baris Admin (atau peran staf sumber) untuk menyalin hak akses dasar.',
  ]);
  await page.screenshot({ path: path.join(OUT_DIR, '01_daftar_peran_klik_duplikat.png'), fullPage: false });
  await clearAnnotations(page);

  // 2. Modal Duplikat Terbuka + Keterangan
  await adminRow.locator('button:has-text("Duplikat")').click();
  await page.waitForTimeout(250);
  await page.fill('#dup-name', 'Operasional Umum');
  await highlightSelector(page, '#dup-name', '2. Isi nama peran baru');
  await addBanner(page, 'LANGKAH 2: ISI NAMA PERAN DUPLIKAT', [
    'Masukkan nama peran baru, misalnya: "Operasional Umum".',
    'Centang hak akses awal akan disalin dari peran Admin.',
    'Klik tombol hijau "Buat duplikat" untuk melanjutkan ke pengaturan centang.',
  ]);
  await page.screenshot({ path: path.join(OUT_DIR, '02_modal_duplikat_isi_nama.png'), fullPage: false });
  await clearAnnotations(page);

  // 3. Contoh GAGAL Duplikat (nama peran sudah dipakai)
  await page.fill('#dup-name', 'Admin');
  await page.locator('button[type="submit"]:has-text("Buat duplikat")').click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText('sudah dipakai');
  await addBanner(page, 'CONTOH VALIDASI GAGAL: NAMA SUDAH DIPAKAI', [
    'Jika memasukkan nama peran yang sudah ada (mis. "Admin"), sistem menolak.',
    'Pesan error & solusi tampil otomatis di bagian atas layar.',
  ], 'red');
  await page.screenshot({ path: path.join(OUT_DIR, '03_duplikat_gagal_nama_sama.png'), fullPage: false });
  await clearAnnotations(page);

  // 4. Duplikat BERHASIL -> masuk ke Edit Peran & isi Keterangan "umum"
  const adminRow2 = page.locator('tbody tr').filter({ has: page.locator('td:first-child a', { hasText: /^Admin$/ }) }).first();
  await adminRow2.locator('button:has-text("Duplikat")').click();
  await page.waitForTimeout(250);
  await page.fill('#dup-name', 'Operasional Umum');
  await page.locator('button[type="submit"]:has-text("Buat duplikat")').click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText('dibuat dari Admin');

  await page.fill('#role-desc', 'umum');
  await highlightSelector(page, '#role-desc', '3. Isi keterangan "umum"');
  await addBanner(page, 'LANGKAH 3: DUPLIKAT BERHASIL & ISI KETERANGAN "umum"', [
    'Peran "Operasional Umum" berhasil dibuat dari salinan Admin.',
    'Isi kolom Keterangan (opsional) dengan "umum" sebagai penanda peran operasional standar.',
    'Selanjutnya atur centang hak akses di 8 modul di bawah sesuai kebutuhan operasional.',
  ]);
  await page.screenshot({ path: path.join(OUT_DIR, '04_duplikat_berhasil_isi_keterangan_umum.png'), fullPage: false });
  await clearAnnotations(page);

  // Terapkan centang Operasional Umum langsung di UI Alpine checklist
  await page.evaluate((allowedArr) => {
    const allowed = new Set(allowedArr);
    const root = document.querySelector('[x-data^="accessChecklist"]');
    if (!root) return;
    // Gunakan Alpine data untuk menyetel checkedSet secara akurat
    const data = (window as any).Alpine?.$data(root);
    if (data) {
      data.checkedSet = {};
      for (const k of allowed) {
        if (data.allKeys.includes(k)) {
          data.checkedSet[k] = true;
        }
      }
    }
  }, Array.from(OPERATIONAL_KEYS));
  await page.waitForTimeout(250);

  // 5-12. Screenshot setiap modul dengan keterangan di dalam browser
  const moduleGuides = [
    {
      id: 'sec-penjualan',
      file: '05_modul_01_penjualan.png',
      title: 'HAK AKSES OPERASIONAL — 1. MODUL PENJUALAN',
      tone: 'green' as const,
      lines: [
        'DICENTANG: Lihat, Tambah, Ubah, Ajukan Approve, Cetak (Penawaran, SO, DO, SJ, Jadwal Kirim, Invoice, Coretax, Terima Pembayaran, Retur, Nota Kredit, Laporan).',
        'TIDAK DICENTANG: Approve / Tolak, Hapus Draft, Batalkan / Void (khusus Sales Manager / Finance / Owner).',
      ],
    },
    {
      id: 'sec-gudang',
      file: '06_modul_02_gudang_stok.png',
      title: 'HAK AKSES OPERASIONAL — 2. MODUL GUDANG & STOK',
      tone: 'green' as const,
      lines: [
        'DICENTANG: Siapkan & Kirim (Lihat, Cek/Ubah Qty, Konfirmasi Stok DO, Retur DO), Terima Barang, Cek Stok, Pindah Stok (Tambah/Ubah/Kirim/Terima), Stock Opname (Tambah/Hitung), Penyesuaian, Laporan.',
        'TIDAK DICENTANG: Hapus, Approve/Tolak Penyesuaian/Opname/Mutasi, dan Void (khusus Inventory Manager / Owner).',
      ],
    },
    {
      id: 'sec-manufaktur',
      file: '07_modul_03_manufaktur.png',
      title: 'HAK AKSES OPERASIONAL — 3. MODUL MANUFAKTUR',
      tone: 'green' as const,
      lines: [
        'DICENTANG: BOM (Lihat & Cetak), SPK (Lihat, Tambah, Ubah, Mulai, Cetak), Pengeluaran Bahan, Hasil Produksi, dan QC Pabrik (Proses QC).',
        'TIDAK DICENTANG: Hapus, Batalkan/Void, dan Ubah Resep BOM (khusus PPIC / Inventory Manager).',
      ],
    },
    {
      id: 'sec-pembelian',
      file: '08_modul_04_pembelian.png',
      title: 'HAK AKSES OPERASIONAL — 4. MODUL PEMBELIAN',
      tone: 'green' as const,
      lines: [
        'DICENTANG: Permintaan (OR) & Pesanan (PO) untuk Lihat, Tambah, Ubah, Cetak; serta Retur Pembelian (Lihat, Tambah, Ubah, Cetak) & Laporan.',
        'TIDAK DICENTANG: Approve OR/PO, Invoice Pembelian, Tagihan Biaya Vendor, Pembayaran Hutang, Hapus (khusus Purchasing Manager & Keuangan).',
      ],
    },
    {
      id: 'sec-keuangan',
      file: '09_modul_05_keuangan.png',
      title: 'HAK AKSES OPERASIONAL — 5. MODUL KEUANGAN',
      tone: 'amber' as const,
      lines: [
        'DICENTANG: HANYA "Permintaan Bayar" (Lihat, Buat/Ajukan, Ubah Draf, Cetak) untuk pengajuan biaya operasional.',
        'TIDAK DICENTANG: Kas & Bank, Buku Besar & Jurnal, Tutup Buku, Bagan Akun (COA), Aset Tetap, dan Laporan Keuangan (khusus Tim Keuangan/Akuntansi).',
      ],
    },
    {
      id: 'sec-laporan',
      file: '10_modul_06_pusat_laporan.png',
      title: 'HAK AKSES OPERASIONAL — 6. MODUL PUSAT LAPORAN',
      tone: 'green' as const,
      lines: [
        'DICENTANG: Pusat Laporan, Detail Penjualan, Stok Barang Terjual, Cetak Banyak Produk (Lihat & Cetak PDF).',
        'TIDAK DICENTANG: Lihat Nilai (Harga Pokok), Ringkasan Bisnis, Laba per Produk & Customer, Modal Tertahan di Stok (khusus Owner/Finance).',
      ],
    },
    {
      id: 'sec-master',
      file: '11_modul_07_data_master.png',
      title: 'HAK AKSES OPERASIONAL — 7. MODUL DATA MASTER',
      tone: 'amber' as const,
      lines: [
        'DICENTANG TERBATAS: Customer (Lihat & Tambah), serta Lihat (view) untuk Produk, Gudang & Rak, Kategori, Satuan, Armada & Driver.',
        'TIDAK DICENTANG: Ubah/Hapus Master, Cabang, Supplier, Mata Uang & Kurs, Tarif Pajak (khusus Manager/Admin).',
      ],
    },
    {
      id: 'sec-pengaturan',
      file: '12_modul_08_pengaturan.png',
      title: 'HAK AKSES OPERASIONAL — 8. MODUL PENGATURAN',
      tone: 'red' as const,
      lines: [
        'KOSONGKAN SEMUA (TIDAK DICENTANG): Pengguna dan Aturan Persetujuan khusus untuk Admin, IT Support, dan Owner.',
        'Peran & Hak Akses serta Export/Import Excel juga otomatis terkunci hanya untuk Owner / Super Admin.',
      ],
    },
  ];

  for (const mod of moduleGuides) {
    const sec = page.locator(`#${mod.id}`);
    await sec.scrollIntoViewIfNeeded();
    await page.waitForTimeout(200);
    await addBanner(page, mod.title, mod.lines, mod.tone);
    // Scroll slightly above section so header + rows are framed cleanly
    await page.evaluate((id) => {
      const el = document.getElementById(id);
      if (el) {
        const y = el.getBoundingClientRect().top + window.scrollY - 70;
        window.scrollTo({ top: Math.max(0, y), behavior: 'instant' as ScrollBehavior });
      }
    }, mod.id);
    await page.waitForTimeout(150);
    await page.screenshot({ path: path.join(OUT_DIR, mod.file), fullPage: false });
    await clearAnnotations(page);
  }

  // 13. Simpan Perubahan & Verifikasi Alert Berhasil
  await page.locator('button[type="submit"]:has-text("Simpan akses peran")').click();
  await page.waitForLoadState('networkidle');
  await expect(page.locator('body')).toContainText('tersimpan');
  await addBanner(page, 'LANGKAH 4: SIMPAN AKSES PERAN BERHASIL', [
    'Notifikasi hijau muncul: akses peran Operasional Umum (keterangan "umum") tersimpan.',
    'Perubahan berlaku langsung untuk semua pengguna yang memakai peran ini.',
  ]);
  await page.screenshot({ path: path.join(OUT_DIR, '13_simpan_akses_operasional_berhasil.png'), fullPage: false });

  // Bersihkan peran sementara agar DB tetap bersih
  await page.goto(`${BASE_URL}/pengaturan/peran?search=Operasional+Umum`, { timeout: 45000 });
  await page.waitForLoadState('networkidle');
  const tempRow = page.locator('tbody tr').filter({ has: page.locator('td:first-child a', { hasText: /^Operasional Umum$/ }) });
  if (await tempRow.count()) {
    await tempRow.first().locator('button:has-text("Hapus")').click();
    await page.waitForTimeout(200);
    await page.locator('button[type="submit"]:has-text("Ya, hapus peran")').click();
    await page.waitForLoadState('networkidle');
  }
});

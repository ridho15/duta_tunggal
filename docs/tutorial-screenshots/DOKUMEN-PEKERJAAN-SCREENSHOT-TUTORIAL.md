# DOKUMEN PEKERJAAN: PENGAMBILAN SCREENSHOT TUTORIAL PER HALAMAN, MODUL, FITUR & ROLE
**Proyek:** Duta Tunggal ERP (`duta_tunggal`)  
**Tujuan:** Menyediakan aset screenshot beresolusi tinggi, terstruktur per **Role → Modul → Fitur**, lengkap dengan kondisi **Halaman Utama (Index/List)**, **Form Kosong/Isian**, **Form Submit GAGAL (Validasi/Error Terlihat Jelas)**, **Form Submit BERHASIL (Sukses Terlihat Jelas)**, **Halaman Detail & Aksi Workflow**, serta **Pembatasan Akses (RBAC 403/Hidden)** sebagai bahan baku pembuatan **Video Tutorial**.  
**Sumber Kebenaran Kode (Terverifikasi):**
- Rute Aplikasi: `routes/web.php`, `routes/auth.php` (total 653 rute terdaftar pada artisan route list)
- Katalog Akses & Fitur: `config/access.php`, `config/menu_access.php`, `app/Support/Access.php`, `app/Support/MenuAccess.php`
- Akses Bawaan Menu per Role: `database/data/access_default_views.php`
- Daftar Role & Akun Uji: `database/seeders/RoleSeeder.php`, `database/seeders/UserSeeder.php`
- Navigasi Sidebar & Topbar: `resources/views/layouts/partials/sidebar.blade.php`, `resources/views/layouts/partials/topbar.blade.php`

---

## 1. ATURAN STANDAR PENGAMBILAN SCREENSHOT & ANTI-HALUSINASI

1. **Resolusi & Kualitas Video Tutorial:**
   - Viewport browser standar desktop: **`1440 x 900`** (atau **`1920 x 1080`** saat eksekusi Playwright).
   - Gunakan `fullPage: false` untuk frame video tutorial standar agar proporsi layar konsisten (kecuali form panjang yang butuh konteks penuh, gunakan `fullPage: true` atau capture area form + alert secara jelas).
   - Pastikan animasi/loading skeleton sudah selesai (`networkidle` / tunggu elemen utama tampil) sebelum mengambil screenshot.
2. **Standar Screenshot Form Submit GAGAL & BERHASIL (WAJIB pada setiap halaman ber-form):**
   - **`02_form_create.png`** (atau `edit` / `modal`): Tampilan form sebelum/saat diisi.
   - **`03_submit_gagal.png`**: Kondisi setelah menekan tombol Submit dengan data tidak valid / kosong / melanggar aturan bisnis (mis. qty melebihi stok, field wajib kosong, tanggal tidak valid). **Wajib** memperlihatkan pesan error validasi / banner alert merah di layar secara terbaca jelas dan tidak terpotong.
   - **`04_submit_berhasil.png`**: Kondisi setelah menekan tombol Submit dengan data valid. **Wajib** memperlihatkan pesan sukses (flash alert hijau / notifikasi berhasil) dan/atau data baru yang berhasil tersimpan di tabel/halaman detail.
   - **`07_aksi_<nama>_gagal.png` & `07_aksi_<nama>_berhasil.png`**: Untuk tombol aksi workflow pada halaman detail (`approve`, `reject`, `cancel`, `post`, `confirm`, `void`, `complete`, `start`, dll.), wajib diambil kondisi gagal (jika ada alasan wajib / konfirmasi / batas status) dan berhasil.
3. **Eksekusi Bertahap per Batch (Anti-Terlewat):**
   - Pekerjaan dibagi menjadi **13 Batch (Batch 0 s/d Batch 12)**.
   - Satu batch hanya boleh dinyatakan selesai apabila **seluruh item di batch tersebut berstatus `[x] SUDAH`** dan **lolos Gerbang Verifikasi Batch**.
4. **Protokol Verifikasi Ketat Setiap Batch (Mencegah Hasil Karangan):**
   - **Verifikasi Otomatis (Playwright & File Check):**
     - HTTP status sesuai (200/302 sukses untuk halaman valid; 403/422 untuk uji gagal/RBAC).
     - Tidak ada error PHP/Laravel (`500 Internal Server Error`, `Whoops`, `Exception`, `Undefined variable`).
     - File `.png` benar-benar terbentuk di path target dan ukuran file valid (`> 10 KB`).
   - **Verifikasi Visual (Inspeksi Gambar Langsung):**
     - Setiap gambar hasil batch **wajib dibuka dan diperiksa secara visual** menggunakan alat inspeksi gambar sebelum ditandai `[x] SUDAH`.
     - Hal yang diverifikasi: (a) URL/judul halaman sesuai fitur, (b) badge role di topbar kanan atas sesuai role target, (c) teks alert gagal/berhasil terbaca jelas, (d) tidak ada layout rusak/blank screen/modal menutupi pesan penting.
   - **Bukti Wajib:** Setiap baris pekerjaan wajib mencantumkan **path file bukti screenshot** + **ringkasan hasil verifikasi visual & log test**.

---

## 2. STRUKTUR FOLDER & PENAMAAN FILE OUTPUT

Root folder penyimpanan seluruh aset screenshot tutorial:
```text
docs/tutorial-screenshots/
├── DOKUMEN-PEKERJAAN-SCREENSHOT-TUTORIAL.md
├── 00_shared_auth/
│   ├── 01_login/
│   ├── 02_dashboard_eksekutif_vs_operasional/
│   ├── 03_tanda_tangan_saya/
│   └── 04_pengaturan_akun_livewire/
└── roles/
    ├── 01_owner/
    │   ├── 01_dashboard/
    │   ├── 02_penjualan/
    │   │   ├── 01_penawaran_harga/
    │   │   ├── 02_pesanan_penjualan_so/
    │   │   ├── 03_perintah_kirim_do/
    │   │   ├── 04_surat_jalan_sj/
    │   │   ├── 05_jadwal_kirim/
    │   │   ├── 06_invoice_penjualan/
    │   │   ├── 07_ekspor_faktur_pajak_coretax/
    │   │   ├── 08_terima_pembayaran/
    │   │   ├── 09_retur_penjualan/
    │   │   ├── 10_nota_kredit/
    │   │   └── 11_laporan_penjualan/
    │   ├── 03_kasir_pos/
    │   │   ├── 01_terminal_pos/
    │   │   ├── 02_riwayat_pos/
    │   │   ├── 03_shift_kasir/
    │   │   └── 04_laporan_kasir/
    │   ├── 04_gudang_stok/
    │   │   ├── 01_siapkan_dan_kirim/
    │   │   ├── 02_persetujuan_retur_do/
    │   │   ├── 03_terima_barang/
    │   │   ├── 04_cek_stok_dan_kartu/
    │   │   ├── 05_pindah_stok/
    │   │   ├── 06_stock_opname/
    │   │   ├── 07_penyesuaian_stok/
    │   │   └── 08_laporan_stok_mutasi/
    │   ├── 05_produksi_manufaktur/
    │   │   ├── 01_resep_produksi_bom/
    │   │   ├── 02_perintah_kerja_spk/
    │   │   ├── 03_pengeluaran_bahan/
    │   │   ├── 04_hasil_produksi/
    │   │   └── 05_qc_pabrik/
    │   ├── 06_pembelian/
    │   │   ├── 01_permintaan_or/
    │   │   ├── 02_pesanan_po/
    │   │   ├── 03_invoice_pembelian/
    │   │   ├── 04_tagihan_biaya_vendor/
    │   │   ├── 05_pembayaran_hutang/
    │   │   ├── 06_retur_pembelian/
    │   │   └── 07_laporan_pembelian/
    │   ├── 07_keuangan/
    │   │   ├── 01_permintaan_bayar/
    │   │   ├── 02_kas_dan_bank/
    │   │   ├── 03_transfer_kas_bank/
    │   │   ├── 04_buku_besar_jurnal/
    │   │   ├── 05_tutup_buku/
    │   │   ├── 06_bagan_akun_coa/
    │   │   ├── 07_aset_tetap/
    │   │   ├── 08_depresiasi_aset/
    │   │   ├── 09_mutasi_transfer_aset/
    │   │   ├── 10_disposal_aset/
    │   │   └── 11_laporan_keuangan/
    │   ├── 08_pusat_laporan/
    │   │   ├── 01_hub_pusat_laporan/
    │   │   ├── 02_detail_penjualan/
    │   │   ├── 03_stok_barang_terjual/
    │   │   ├── 04_cetak_banyak_produk/
    │   │   ├── 05_ringkasan_bisnis/
    │   │   ├── 06_laba_produk_customer/
    │   │   └── 07_modal_tertahan_stok/
    │   ├── 09_master_data/
    │   │   ├── 01_produk/
    │   │   ├── 02_customer/
    │   │   ├── 03_supplier/
    │   │   ├── 04_cabang/
    │   │   ├── 05_gudang_dan_rak/
    │   │   ├── 06_kategori/
    │   │   ├── 07_satuan/
    │   │   ├── 08_kendaraan/
    │   │   ├── 09_driver/
    │   │   ├── 10_mata_uang/
    │   │   └── 11_tarif_pajak/
    │   ├── 10_pengaturan/
    │   │   ├── 01_pengguna/
    │   │   ├── 02_akses_per_pengguna/
    │   │   ├── 03_peran_dan_hak_akses/
    │   │   └── 04_aturan_persetujuan/
    │   └── 11_data_transfer/
    │       └── 01_import_export_excel_csv/
    ├── 02_super_admin/         (Subfolder sesuai modul & fitur yang diakses Super Admin)
    ├── 03_admin/               (Subfolder sesuai modul & fitur yang diakses Admin)
    ├── 04_sales_manager/       (...)
    ├── 05_sales/               (...)
    ├── 06_customer_service/    (...)
    ├── 07_kasir/               (...)
    ├── 08_admin_pengiriman/    (...)
    ├── 09_delivery_driver/     (...)
    ├── 10_inventory_manager/   (...)
    ├── 11_admin_inventory/     (...)
    ├── 12_warehouse_staff/     (...)
    ├── 13_checker/             (...)
    ├── 14_purchasing_manager/  (...)
    ├── 15_purchasing/          (...)
    ├── 16_finance_manager/     (...)
    ├── 17_admin_keuangan/      (...)
    ├── 18_accounting/          (...)
    ├── 19_auditor/             (...)
    └── 20_it_support/          (...)
```

### Konvensi Nama File di Dalam Setiap Subfolder Fitur
- `01_index.png` — Halaman daftar / tabel / filter fitur
- `02_create_form.png` — Halaman form tambah baru (atau modal tambah)
- `03_create_gagal.png` — Hasil submit form tambah **GAGAL** (validasi/error alert terlihat jelas)
- `04_create_berhasil.png` — Hasil submit form tambah **BERHASIL** (success alert & data tersimpan)
- `05_show_detail.png` — Halaman detail dokumen/entitas beserta tombol aksinya
- `06_edit_form.png` — Halaman form ubah (jika fitur memiliki route edit)
- `06a_edit_gagal.png` — Hasil submit form ubah **GAGAL**
- `06b_edit_berhasil.png` — Hasil submit form ubah **BERHASIL**
- `07_aksi_<nama>_gagal.png` — Hasil submit aksi workflow **GAGAL** (mis. `07_aksi_approve_gagal.png`)
- `07_aksi_<nama>_berhasil.png` — Hasil submit aksi workflow **BERHASIL** (mis. `07_aksi_approve_berhasil.png`)
- `08_rbac_403.png` — Penolakan akses (khusus role yang tidak berwenang / uji batas akses)

---

## 3. RINGKASAN PROGRESS EKSEKUSI PER BATCH

| Batch | Judul Batch | Cakupan Role / Modul | Jumlah Item | Status | Tanggal Selesai | Bukti Verifikasi Batch |
| :---: | :--- | :--- | :---: | :---: | :---: | :--- |
| **Batch 0** | Pra-syarat, Auth, Dashboard & Profil | Shared (`guest` & all roles) | 6 | `[ ] BELUM` | - | - |
| **Batch 1** | Modul Penjualan Lengkap | `Owner` (11 Fitur Penjualan) | 11 | `[ ] BELUM` | - | - |
| **Batch 2** | Modul Kasir POS & Gudang/Stok | `Owner` (4 Fitur POS + 8 Fitur Gudang) | 12 | `[ ] BELUM` | - | - |
| **Batch 3** | Modul Manufaktur & Pembelian | `Owner` (5 Manufaktur + 7 Pembelian) | 12 | `[ ] BELUM` | - | - |
| **Batch 4** | Modul Keuangan & Akuntansi | `Owner` (11 Fitur/Sub-fitur Keuangan) | 11 | `[ ] BELUM` | - | - |
| **Batch 5** | Modul Pusat Laporan & Master Data | `Owner` (7 Laporan + 11 Master Data) | 18 | `[ ] BELUM` | - | - |
| **Batch 6** | Pengaturan, Data Transfer & Preview Laporan | `Owner` (4 Pengaturan + 1 Data Transfer + Preview) | 6 | `[ ] BELUM` | - | - |
| **Batch 7** | Per-Role: Grup Penjualan & Kasir POS | `Sales Manager`, `Sales`, `Customer Service`, `Kasir` | 4 Role | `[ ] BELUM` | - | - |
| **Batch 8** | Per-Role: Grup Pengiriman & Logistik | `Admin Pengiriman`, `Delivery Driver` | 2 Role | `[ ] BELUM` | - | - |
| **Batch 9** | Per-Role: Grup Gudang & Manufaktur | `Inventory Manager`, `Admin Inventory`, `Warehouse Staff`, `Checker` | 4 Role | `[ ] BELUM` | - | - |
| **Batch 10** | Per-Role: Grup Pembelian | `Purchasing Manager`, `Purchasing` | 2 Role | `[ ] BELUM` | - | - |
| **Batch 11** | Per-Role: Grup Keuangan & Audit | `Finance Manager`, `Admin Keuangan`, `Accounting`, `Auditor` | 4 Role | `[ ] BELUM` | - | - |
| **Batch 12** | Per-Role: Super Admin, Admin, IT Support & Audit Akhir | `Super Admin`, `Admin`, `IT Support` + Rekap Final | 4 Item | `[ ] BELUM` | - | - |

---

## 4. RINCIAN PEKERJAAN DETAIL PER BATCH

### BATCH 0 — Pra-syarat Lingkungan, Autentikasi & Halaman Bersama (`00_shared_auth`)
**Target:** Memastikan server lokal (`http://localhost:8009`), database ter-seed dengan 20 role, Playwright siap, serta seluruh halaman bersama (Login, Dashboard, Tanda Tangan, Settings, Logout) terdokumentasi.

| ID | Fitur / Halaman | Route & URL | Form & Skenario Wajib (Gagal & Berhasil) | Folder Output | Status | Bukti & Verifikasi Visual |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B0-01** | Pra-syarat Server & Seeder | `php artisan serve`, `UserSeeder`, `RoleSeeder` | Pastikan 20 role & user uji aktif, Playwright browser Chromium `1440x900` berjalan normal. | `-` | `[ ] BELUM` | - |
| **B0-02** | Halaman Login | `GET /login`, `POST /login` | `01_form_login.png`, `02_login_gagal.png` (password salah / field kosong), `03_login_berhasil.png` (redirect ke `/dashboard`). | `00_shared_auth/01_login/` | `[ ] BELUM` | - |
| **B0-03** | Dashboard Eksekutif & Operasional | `GET /dashboard` | Eksekutif (`Owner` + form filter cabang gagal/berhasil), Operasional (`Sales`/`Gudang`). | `00_shared_auth/02_dashboard_eksekutif_vs_operasional/` | `[ ] BELUM` | - |
| **B0-04** | Tanda Tangan Saya | `GET /tanda-tangan-saya`, `POST /tanda-tangan-saya` | `01_index.png`, `03_submit_gagal.png` (canvas kosong / file > 512KB / format salah), `04_submit_berhasil.png` (upload/gambar TTD tersimpan). | `00_shared_auth/03_tanda_tangan_saya/` | `[ ] BELUM` | - |
| **B0-05** | Pengaturan Profil, Password & Tampilan | `/settings/profile`, `/settings/password`, `/settings/appearance` | `01_profile.png`, `02_password_gagal.png` (password lama salah), `03_password_berhasil.png`, `04_appearance.png`. | `00_shared_auth/04_pengaturan_akun_livewire/` | `[ ] BELUM` | - |
| **B0-06** | Menu Dropdown Profil & Logout | Topbar dropdown + `POST /logout` | `01_dropdown_topbar.png`, `02_logout_berhasil.png` (kembali ke `/login`). | `00_shared_auth/01_login/` | `[ ] BELUM` | - |

---

### BATCH 1 — `01_owner`: Modul Penjualan (`02_penjualan` — 11 Fitur)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/02_penjualan/`

| ID | Fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B1-01** | Penawaran Harga (Quotation) | `penjualan.quotations.*` (`/penjualan/penawaran`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_form`, `06a_edit_gagal`, `06b_edit_berhasil`, `07_aksi_approve_berhasil`, `07_aksi_reject_gagal` (tanpa alasan) / `berhasil`, `07_aksi_revision` | `01_penawaran_harga/` | `[ ] BELUM` | - |
| **B1-02** | Pesanan Penjualan (SO) | `penjualan.so.*` (`/penjualan/so`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_form`, `06a_edit_gagal`, `06b_edit_berhasil`, `07_aksi_approve_berhasil`, `07_aksi_reject_gagal`/`berhasil`, `07_aksi_cancel` | `02_pesanan_penjualan_so/` | `[ ] BELUM` | - |
| **B1-03** | Perintah Kirim (DO) | `penjualan.do.*` (`/penjualan/do`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_confirm_stock_berhasil`, `07_aksi_send_gagal`/`berhasil`, `07_aksi_cancel` | `03_perintah_kirim_do/` | `[ ] BELUM` | - |
| **B1-04** | Surat Jalan (SJ) | `penjualan.sj.*` (`/penjualan/surat-jalan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_cancel_gagal`/`berhasil` | `04_surat_jalan_sj/` | `[ ] BELUM` | - |
| **B1-05** | Jadwal Kirim | `penjualan.schedules.*` (`/penjualan/jadwal-kirim`) | `01_index` (+ quick driver/vehicle modal gagal & berhasil), `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_form`, `06a_edit_gagal`, `06b_edit_berhasil`, `07_aksi_start_berhasil`, `07_aksi_complete_berhasil`, `07_aksi_fail_gagal`/`berhasil` | `05_jadwal_kirim/` | `[ ] BELUM` | - |
| **B1-06** | Invoice Penjualan | `penjualan.invoices.*` (`/penjualan/invoice`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_tax_number_gagal`/`berhasil` | `06_invoice_penjualan/` | `[ ] BELUM` | - |
| **B1-07** | Ekspor Faktur Pajak (Coretax) | `penjualan.coretax.*` (`/penjualan/faktur-pajak-coretax`) | `01_index`, `03_unduh_gagal` (tanpa pilihan/filter invalid), `04_unduh_berhasil`, `06a_pengaturan_gagal`, `06b_pengaturan_berhasil` | `07_ekspor_faktur_pajak_coretax/` | `[ ] BELUM` | - |
| **B1-08** | Terima Pembayaran (Customer Receipt) | `penjualan.receipts.*` (`/penjualan/terima-pembayaran`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_cancel_gagal`/`berhasil`, `08_voucher` | `08_terima_pembayaran/` | `[ ] BELUM` | - |
| **B1-09** | Retur Penjualan | `penjualan.returns.*` (`/penjualan/retur`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_mark_received`, `07_aksi_qc_gagal`/`berhasil`, `07_aksi_approve`/`complete` | `09_retur_penjualan/` | `[ ] BELUM` | - |
| **B1-10** | Nota Kredit (Credit Note) | `penjualan.credit-notes.*` (`/penjualan/nota-kredit`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_issue_berhasil`, `07_aksi_tax_doc_gagal`/`berhasil`, `07_aksi_void` | `10_nota_kredit/` | `[ ] BELUM` | - |
| **B1-11** | Laporan Penjualan | `penjualan.laporan.*` (`/penjualan/laporan`) | `01_index`, `03_filter_gagal` (rentang tanggal terbalik jika divalidasi), `04_filter_berhasil` | `11_laporan_penjualan/` | `[ ] BELUM` | - |

---

### BATCH 2 — `01_owner`: Modul Kasir POS & Gudang/Stok (`03_kasir_pos` & `04_gudang_stok` — 12 Fitur)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/`

| ID | Modul & Fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B2-01** | Kasir: Terminal POS | `kasir.pos.*` (`/kasir`) | `01_index`, `03_transaksi_gagal` (shift belum buka / keranjang kosong / bayar kurang), `04_transaksi_berhasil`, `05_struk` | `03_kasir_pos/01_terminal_pos/` | `[ ] BELUM` | - |
| **B2-02** | Kasir: Riwayat & Detail POS | `kasir.pos.history`, `kasir.pos.show` (`/kasir/riwayat`) | `01_index` (filter riwayat), `05_show_detail` | `03_kasir_pos/02_riwayat_pos/` | `[ ] BELUM` | - |
| **B2-03** | Kasir: Shift Kasir | `kasir.shift.*` (`/kasir/shift`) | `01_index`, `03_buka_shift_gagal`, `04_buka_shift_berhasil`, `05_rekap_summary`, `07_tutup_shift_gagal`/`berhasil` | `03_kasir_pos/03_shift_kasir/` | `[ ] BELUM` | - |
| **B2-04** | Kasir: Laporan POS | `kasir.laporan.*` (`/kasir/laporan`) | `01_index`, `04_filter_berhasil` | `03_kasir_pos/04_laporan_kasir/` | `[ ] BELUM` | - |
| **B2-05** | Gudang: Siapkan & Kirim | `gudang.kiriman.*` (`/gudang/kiriman`) | `01_index` (+ picking list), `02_check_form`, `03_check_gagal` (qty melebihi/invalid), `04_check_berhasil`, `06_edit_qty_gagal`/`berhasil`, `07_retur_form_gagal`/`berhasil` | `04_gudang_stok/01_siapkan_dan_kirim/` | `[ ] BELUM` | - |
| **B2-06** | Gudang: Persetujuan Retur DO | `gudang.retur-do.*` (`/gudang/retur-do`) | `01_index`, `07_aksi_approve_berhasil`, `07_aksi_reject_gagal`/`berhasil` | `04_gudang_stok/02_persetujuan_retur_do/` | `[ ] BELUM` | - |
| **B2-07** | Gudang: Terima Barang | `gudang.penerimaan.*` (`/gudang/penerimaan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_form`, `06a_edit_gagal`, `06b_edit_berhasil`, `07_aksi_confirm`/`void` | `04_gudang_stok/03_terima_barang/` | `[ ] BELUM` | - |
| **B2-08** | Gudang: Cek Stok & Kartu Persediaan | `gudang.stok.*` (`/gudang/stok`) | `01_index` (filter stok), `02_kartu_persediaan` (filter tanggal/produk), `03_kartu_produk` | `04_gudang_stok/04_cek_stok_dan_kartu/` | `[ ] BELUM` | - |
| **B2-09** | Gudang: Pindah Stok (Transfer) | `gudang.transfer.*` (`/gudang/transfer`) | `01_index`, `02_create_form`, `03_create_gagal` (gudang asal=tujuan / stok kurang), `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_request`/`approve`/`ship`/`receive` | `04_gudang_stok/05_pindah_stok/` | `[ ] BELUM` | - |
| **B2-10** | Gudang: Stock Opname | `gudang.opname.*` (`/gudang/opname`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_start`/`save_progress`/`complete`/`approve` | `04_gudang_stok/06_stock_opname/` | `[ ] BELUM` | - |
| **B2-11** | Gudang: Penyesuaian Stok | `gudang.adjustment.*` (`/gudang/penyesuaian`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_approve`/`reject` | `04_gudang_stok/07_penyesuaian_stok/` | `[ ] BELUM` | - |
| **B2-12** | Gudang: Laporan Stok & Mutasi | `gudang.laporan.*` (`/gudang/laporan`) | `01_index`, `04_filter_berhasil` | `04_gudang_stok/08_laporan_stok_mutasi/` | `[ ] BELUM` | - |

---

### BATCH 3 — `01_owner`: Modul Produksi/Manufaktur & Pembelian (`05_produksi_manufaktur` & `06_pembelian` — 12 Fitur)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/`

| ID | Modul & Fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B3-01** | Manufaktur: Resep Produksi (BOM) | `manufaktur.bom.*` (`/manufaktur/bom`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_toggle_active` | `05_produksi_manufaktur/01_resep_produksi_bom/` | `[ ] BELUM` | - |
| **B3-02** | Manufaktur: Perintah Kerja (SPK) | `manufaktur.spk.*` (`/manufaktur/spk`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_start`/`cancel` | `05_produksi_manufaktur/02_perintah_kerja_spk/` | `[ ] BELUM` | - |
| **B3-03** | Manufaktur: Pengeluaran Bahan | `manufaktur.material-issue.*` (`/manufaktur/material-issue`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_submit`/`confirm`/`complete` | `05_produksi_manufaktur/03_pengeluaran_bahan/` | `[ ] BELUM` | - |
| **B3-04** | Manufaktur: Hasil Produksi | `manufaktur.production.*` (`/manufaktur/production`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_finish`/`revert` | `05_produksi_manufaktur/04_hasil_produksi/` | `[ ] BELUM` | - |
| **B3-05** | Manufaktur: QC Pabrik | `manufaktur.qc.*` (`/manufaktur/qc`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_process_form`, `06a_process_gagal`, `06b_process_berhasil` | `05_produksi_manufaktur/05_qc_pabrik/` | `[ ] BELUM` | - |
| **B3-06** | Pembelian: Permintaan (OR) | `pembelian.or.*` (`/pembelian/permintaan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_request`/`approve`/`reject`/`close` | `06_pembelian/01_permintaan_or/` | `[ ] BELUM` | - |
| **B3-07** | Pembelian: Pesanan (PO) | `pembelian.po.*` (`/pembelian/po`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_approve`/`close`/`cancel` | `06_pembelian/02_pesanan_po/` | `[ ] BELUM` | - |
| **B3-08** | Pembelian: Invoice Pembelian | `pembelian.invoices.*` (`/pembelian/invoice`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_post`, `07_landed_cost_gagal`/`berhasil` | `06_pembelian/03_invoice_pembelian/` | `[ ] BELUM` | - |
| **B3-09** | Pembelian: Tagihan Biaya Vendor | `pembelian.cost-bills.*` (`/pembelian/tagihan-biaya-vendor`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_cancel` | `06_pembelian/04_tagihan_biaya_vendor/` | `[ ] BELUM` | - |
| **B3-10** | Pembelian: Pembayaran Hutang | `pembelian.payments.*` (`/pembelian/pembayaran`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_post`/`cancel` | `06_pembelian/05_pembayaran_hutang/` | `[ ] BELUM` | - |
| **B3-11** | Pembelian: Retur Pembelian | `pembelian.returns.*` (`/pembelian/retur`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_submit`/`approve`/`reject`/`resolution` | `06_pembelian/06_retur_pembelian/` | `[ ] BELUM` | - |
| **B3-12** | Pembelian: Laporan Pembelian | `pembelian.laporan.*` (`/pembelian/laporan`) | `01_index`, `04_filter_berhasil` | `06_pembelian/07_laporan_pembelian/` | `[ ] BELUM` | - |

---

### BATCH 4 — `01_owner`: Modul Keuangan & Akuntansi (`07_keuangan` — 11 Fitur/Sub-fitur)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/07_keuangan/`

| ID | Fitur / Sub-fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B4-01** | Permintaan Bayar (Non-Barang) | `keuangan.payment-requests.*` (`/keuangan/permintaan-bayar`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_ajukan`/`setujui`/`tolak`/`bayar`/`batal` | `01_permintaan_bayar/` | `[ ] BELUM` | - |
| **B4-02** | Kas & Bank (Mutasi Masuk/Keluar) | `keuangan.cashbank.*` (`/keuangan/kas-bank`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_delete` | `02_kas_dan_bank/` | `[ ] BELUM` | - |
| **B4-03** | Transfer Antar Kas & Bank | `keuangan.cashbank.transfer.*` (`/keuangan/transfer/create`) | `02_create_form`, `03_create_gagal` (akun asal=tujuan / saldo kurang), `04_create_berhasil`, `05_show_detail`, `07_aksi_cancel` | `03_transfer_kas_bank/` | `[ ] BELUM` | - |
| **B4-04** | Buku Besar & Jurnal Umum | `keuangan.journal.*` (`/keuangan/jurnal`, `/keuangan/jurnal/buku-besar`) | `01_index`, `01b_buku_besar_ledger`, `02_create_form`, `03_create_gagal` (debit != kredit), `04_create_berhasil`, `05_show_detail`, `07_aksi_reverse` | `04_buku_besar_jurnal/` | `[ ] BELUM` | - |
| **B4-05** | Tutup Buku (Periode Akuntansi) | `keuangan.period.*` (`/keuangan/tutup-buku`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_close_form`, `06a_close_gagal`/`berhasil`, `07_aksi_reopen` | `05_tutup_buku/` | `[ ] BELUM` | - |
| **B4-06** | Bagan Akun (COA) | `master.coa.*` (`/master/coa`) | `01_index`, `02_create_form`, `03_create_gagal` (kode duplikat/kosong), `04_create_berhasil`, `06_edit_form`, `06a_edit_gagal`, `06b_edit_berhasil` | `06_bagan_akun_coa/` | `[ ] BELUM` | - |
| **B4-07** | Aset Tetap (Utama) | `keuangan.asset.*` (`/keuangan/aset`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_aksi_post_journal`/`calc_depreciation` | `07_aset_tetap/` | `[ ] BELUM` | - |
| **B4-08** | Depresiasi Bulanan Aset | `keuangan.asset.depreciation.*` (`/keuangan/aset/depresiasi`) | `01_index`, `03_process_monthly_gagal`/`berhasil`, `07_process_single`/`reverse` | `08_depresiasi_aset/` | `[ ] BELUM` | - |
| **B4-09** | Mutasi Transfer Aset | `keuangan.asset.transfer.*` (`/keuangan/aset/transfer`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_approve`/`complete`/`cancel` | `09_mutasi_transfer_aset/` | `[ ] BELUM` | - |
| **B4-10** | Disposal / Pelepasan Aset | `keuangan.asset.disposal.*` (`/keuangan/aset/disposal`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `07_aksi_void` | `10_disposal_aset/` | `[ ] BELUM` | - |
| **B4-11** | Laporan Keuangan (TB, Laba Rugi, Neraca) | `laporan.financial.*` (`/laporan/keuangan`) | `01_neraca_saldo`, `02_laba_rugi`, `03_neraca`, `04_filter_berhasil` | `11_laporan_keuangan/` | `[ ] BELUM` | - |

---

### BATCH 5 — `01_owner`: Modul Pusat Laporan & Master Data (`08_pusat_laporan` & `09_master_data` — 18 Fitur)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/`

| ID | Modul & Fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B5-01** | Pusat Laporan (Hub) | `laporan.pusat.index` (`/laporan`) | `01_index` (tampilan semua kartu laporan) | `08_pusat_laporan/01_hub_pusat_laporan/` | `[ ] BELUM` | - |
| **B5-02** | Laporan: Detail Penjualan | `laporan.penjualan-detail.index` (`/laporan/detail-penjualan`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/02_detail_penjualan/` | `[ ] BELUM` | - |
| **B5-03** | Laporan: Stok Barang Terjual | `laporan.stok-terjual.index` (`/laporan/stok-terjual`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/03_stok_barang_terjual/` | `[ ] BELUM` | - |
| **B5-04** | Laporan: Cetak Banyak Produk | `laporan.cetak-produk.index` (`/laporan/cetak-produk`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/04_cetak_banyak_produk/` | `[ ] BELUM` | - |
| **B5-05** | Laporan: Ringkasan Bisnis | `laporan.ringkasan-bisnis.index` (`/laporan/ringkasan-bisnis`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/05_ringkasan_bisnis/` | `[ ] BELUM` | - |
| **B5-06** | Laporan: Laba per Produk & Customer | `laporan.laba-produk-customer.index` (`/laporan/laba-produk-customer`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/06_laba_produk_customer/` | `[ ] BELUM` | - |
| **B5-07** | Laporan: Modal Tertahan di Stok | `laporan.stok-lambat.index` (`/laporan/modal-tertahan-stok`) | `01_index`, `04_filter_berhasil` | `08_pusat_laporan/07_modal_tertahan_stok/` | `[ ] BELUM` | - |
| **B5-08** | Master: Produk | `master.products.*` (`/master/produk`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_toggle_active` | `09_master_data/01_produk/` | `[ ] BELUM` | - |
| **B5-09** | Master: Customer | `master.customers.*` (`/master/customer`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil` | `09_master_data/02_customer/` | `[ ] BELUM` | - |
| **B5-10** | Master: Supplier | `master.suppliers.*` (`/master/supplier`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_toggle_active`/`merge` | `09_master_data/03_supplier/` | `[ ] BELUM` | - |
| **B5-11** | Master: Cabang | `master.cabang.*` (`/master/cabang`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/04_cabang/` | `[ ] BELUM` | - |
| **B5-12** | Master: Gudang & Rak | `master.gudang.*`, `master.rak.*` (`/master/gudang`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail` (+ form tambah/ubah Rak gagal & berhasil), `06_edit_gagal`/`berhasil` | `09_master_data/05_gudang_dan_rak/` | `[ ] BELUM` | - |
| **B5-13** | Master: Kategori Produk | `master.kategori.*` (`/master/kategori`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/06_kategori/` | `[ ] BELUM` | - |
| **B5-14** | Master: Satuan (UOM) | `master.satuan.*` (`/master/satuan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/07_satuan/` | `[ ] BELUM` | - |
| **B5-15** | Master: Armada Kendaraan | `master.kendaraan.*` (`/master/kendaraan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/08_kendaraan/` | `[ ] BELUM` | - |
| **B5-16** | Master: Driver | `master.driver.*` (`/master/driver`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/09_driver/` | `[ ] BELUM` | - |
| **B5-17** | Master: Mata Uang & Kurs | `master.mata-uang.*` (`/master/mata-uang`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/10_mata_uang/` | `[ ] BELUM` | - |
| **B5-18** | Master: Tarif Pajak | `master.pajak.*` (`/master/pajak`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `09_master_data/11_tarif_pajak/` | `[ ] BELUM` | - |

---

### BATCH 6 — `01_owner`: Modul Pengaturan, Data Transfer & Standalone Report Previews (6 Item)
**Akun Uji:** `owner@example.com` (Role: `Owner`)  
**Base Folder:** `docs/tutorial-screenshots/roles/01_owner/`

| ID | Modul & Fitur | Route Utama (`routes/web.php`) | Daftar Screenshot Wajib | Subfolder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :--- | :---: | :--- |
| **B6-01** | Pengaturan: Pengguna | `settings.users.*` (`/pengaturan/pengguna`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `05_show_detail`, `06_edit_gagal`/`berhasil`, `07_toggle_active`/`reset_password` | `10_pengaturan/01_pengguna/` | `[ ] BELUM` | - |
| **B6-02** | Pengaturan: Akses per Pengguna | `settings.users.access.*` (`/pengaturan/pengguna/{user}/akses`) | `01_edit_form`, `03_simpan_gagal`/`salin_gagal`, `04_simpan_berhasil`, `07_salin_berhasil`/`reset` | `10_pengaturan/02_akses_per_pengguna/` | `[ ] BELUM` | - |
| **B6-03** | Pengaturan: Peran & Hak Akses | `settings.roles.*` (`/pengaturan/peran`) | `01_index` (+ modal duplikat gagal & berhasil), `02_create_form`, `03_create_gagal` (nama peran kosong/duplikat), `04_create_berhasil`, `06_edit_checklist`, `06b_edit_berhasil` | `10_pengaturan/03_peran_dan_hak_akses/` | `[ ] BELUM` | - |
| **B6-04** | Pengaturan: Aturan Persetujuan | `settings.approval-rules.*` (`/pengaturan/aturan-persetujuan`) | `01_index`, `02_create_form`, `03_create_gagal`, `04_create_berhasil`, `06_edit_gagal`/`berhasil` | `10_pengaturan/04_aturan_persetujuan/` | `[ ] BELUM` | - |
| **B6-05** | Data Transfer: Export & Import Excel/CSV | `data-transfer.*` (`/data/{page}/import`) | `01_tombol_bar_export_import` (pada halaman list master/transaksi), `02_import_form`, `03_import_check_gagal` (file bukan Excel/CSV atau kolom salah), `04_import_check_berhasil`, `05_import_store_berhasil` | `11_data_transfer/01_import_export_excel_csv/` | `[ ] BELUM` | - |
| **B6-06** | Standalone Report Previews | `reports.*` (`/reports/stock-report/preview`, `/reports/trial-balance/preview`, `/reports/cogm/preview`, `/reports/financial-statement/preview`, `/reports/ageing-report/preview`, `/reports/hpp/preview`, `/reports/cash-flow/preview`, dll.) | Screenshot pratinjau HTML untuk masing-masing laporan keuangan & stok lanjutan | `08_pusat_laporan/08_preview_laporan_lanjutan/` | `[ ] BELUM` | - |

---

### BATCH 7 — Per-Role: Grup Penjualan & Kasir POS (4 Role)
Masing-masing role wajib direkam mulai dari **Dashboard/Beranda (tampilan sidebar khusus role tersebut)**, semua **modul & fitur yang boleh diakses** (index, form gagal & berhasil sesuai izin aksinya), serta **1 contoh pembatasan RBAC (`403` / tombol nonaktif)** pada fitur di luar wewenangnya.

| ID | Role (`UserSeeder.php`) | Modul & Fitur yang Diakses (`access_default_views.php` & `MenuAccess`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B7-01** | `Sales Manager` (`sales_manager@example.com`) | Beranda, **Penjualan** (Penawaran + Approve/Reject, SO + Approve/Reject, Nota Kredit, Retur Penjualan, Laporan Penjualan), **Kasir POS** (akses manajerial), **Pusat Laporan**, **Master Data** (Customer, Kategori). Uji form gagal & berhasil + aksi approval manajer. | `roles/04_sales_manager/` | `[ ] BELUM` | - |
| **B7-02** | `Sales` (`sales@example.com`) | Beranda Operasional, **Penjualan** (Penawaran — tanpa tombol Approve/Reject, SO, DO, Retur Penjualan, Laporan Penjualan), **Master** (Customer, Kategori view). Uji submit gagal & berhasil + bukti `403` saat coba approve Penawaran. | `roles/05_sales/` | `[ ] BELUM` | - |
| **B7-03** | `Customer Service` (`customer_service@example.com`) | Beranda Operasional, **Penjualan** (Penawaran — tanpa Approve/Reject, SO, DO, Retur Penjualan, Laporan Penjualan), **Master** (Customer, Kategori). Uji submit gagal & berhasil + bukti pembatasan aksi. | `roles/06_customer_service/` | `[ ] BELUM` | - |
| **B7-04** | `Kasir` (`kasir@example.com`) | Beranda Operasional, **Kasir POS** (Terminal POS, Riwayat, Shift Buka/Tutup), **Penjualan** (SO — hanya lihat & response sesuai batas harga, DO, Invoice, Terima Pembayaran + Voucher miliknya, Nota Kredit), **Keuangan** (Kas & Bank view), **Master** (Customer). Uji transaksi POS gagal/berhasil & terima pembayaran gagal/berhasil. | `roles/07_kasir/` | `[ ] BELUM` | - |

---

### BATCH 8 — Per-Role: Grup Pengiriman & Logistik (2 Role)

| ID | Role (`UserSeeder.php`) | Modul & Fitur yang Diakses (`access_default_views.php` & `RoleSeeder.php`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B8-01** | `Admin Pengiriman` (`admin_pengiriman@example.com`) | Beranda Operasional, **Penjualan/Pengiriman** (SO lihat, DO buat/ubah/request tanpa hapus & tanpa konfirmasi stok gudang, Surat Jalan buat/ubah/request, Jadwal Kirim buat/ubah/update status, Invoice lihat/buat/ubah, Retur Produk), **Master** (Gudang, Armada Kendaraan & Driver). Uji buat DO/SJ/Jadwal Kirim gagal & berhasil + bukti pembatasan hapus/konfirmasi gudang. | `roles/08_admin_pengiriman/` | `[ ] BELUM` | - |
| **B8-02** | `Delivery Driver` (`delivery_driver@example.com`) | Beranda Operasional, **Pengiriman** (DO lihat, Surat Jalan lihat, Jadwal Kirim lihat & update status pengiriman, Invoice lihat), **Master** (Gudang, Armada lihat). Uji form update status jadwal kirim gagal/berhasil + bukti `403` untuk modul non-logistik. | `roles/09_delivery_driver/` | `[ ] BELUM` | - |

---

### BATCH 9 — Per-Role: Grup Gudang & Manufaktur (4 Role)

| ID | Role (`UserSeeder.php`) | Modul & Fitur yang Diakses (`access_default_views.php` & `MenuAccess`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B9-01** | `Inventory Manager` (`inventory_manager@example.com`) | Beranda Operasional, **Gudang & Stok** (8 fitur penuh + boleh lihat harga PO), **Manufaktur** (BOM, SPK, Material Issue, Hasil Produksi, QC Pabrik), **Pembelian** (Permintaan OR), **Master** (Gudang & Rak, Armada, Satuan, Produk/Kategori). Uji form gagal/berhasil + approval opname/transfer/adjustment. | `roles/10_inventory_manager/` | `[ ] BELUM` | - |
| **B9-02** | `Admin Inventory` (`admin_inventory@example.com`) | Beranda Operasional, **Gudang & Stok** (8 fitur — harga PO disembunyikan untuk staf non-manajer), **Manufaktur** (5 fitur), **Pembelian** (OR), **Master** (Gudang, Armada, Satuan). Uji form gagal/berhasil + verifikasi harga PO tidak tampil. | `roles/11_admin_inventory/` | `[ ] BELUM` | - |
| **B9-03** | `Warehouse Staff` (`warehouse_staff@example.com`) | Beranda Operasional, **Gudang & Stok** (Siapkan & Kirim, Retur DO, Terima Barang tanpa harga PO, Cek Stok, Pindah Stok, Stock Opname, Penyesuaian, Laporan), **Manufaktur** (5 fitur), **Pembelian** (OR). Uji cek kirim/terima barang/opname gagal & berhasil. | `roles/12_warehouse_staff/` | `[ ] BELUM` | - |
| **B9-04** | `Checker` (`checker@example.com`) | Beranda Operasional, **Gudang & Stok** (Siapkan & Kirim / Cek Qty & Konfirmasi Stok DO, Terima Barang / QC tanpa harga PO, Cek Stok, Opname, Transfer, Adjustment, Laporan), **Manufaktur** (QC Pabrik & terkait). Uji submit cek DO gagal/berhasil + pembatasan akses keuangan. | `roles/13_checker/` | `[ ] BELUM` | - |

---

### BATCH 10 — Per-Role: Grup Pembelian (2 Role)

| ID | Role (`UserSeeder.php`) | Modul & Fitur yang Diakses (`access_default_views.php` & `RoleSeeder.php`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B10-01** | `Purchasing Manager` (`purchasing_manager@example.com`) | Beranda Operasional, **Pembelian** (OR + Approve/Reject, PO + Approve/Close/Cancel, Invoice Pembelian + Tagihan Biaya Vendor, Pembayaran Hutang, Retur Pembelian, Laporan Pembelian), **Gudang** (Terima Barang + harga PO tampil, Cek Stok, Laporan Stok), **Master** (Produk, Supplier, Gudang, Kategori, Satuan). Uji buat & approve OR/PO gagal & berhasil. | `roles/14_purchasing_manager/` | `[ ] BELUM` | - |
| **B10-02** | `Purchasing` (`purchasing@example.com`) | Beranda Operasional, **Pembelian** (OR buat/ajukan, PO buat/ubah, Invoice Pembelian, Retur Pembelian, Laporan Pembelian), **Gudang** (Terima Barang lihat, Cek Stok, Laporan Stok), **Master** (Produk, Supplier, Gudang, Kategori, Satuan view). Uji buat OR/PO gagal & berhasil + bukti pembatasan approve/hapus permanen. | `roles/15_purchasing/` | `[ ] BELUM` | - |

---

### BATCH 11 — Per-Role: Grup Keuangan & Audit (4 Role)

| ID | Role (`UserSeeder.php`) | Modul & Fitur yang Diakses (`access_default_views.php` & `MenuAccess`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B11-01** | `Finance Manager` (`finance_manager@example.com`) | Dashboard Eksekutif, **Keuangan** (Permintaan Bayar Approve/Bayar, Kas & Bank, Transfer Kas/Bank, Buku Besar & Jurnal, Tutup Buku, COA, Aset Tetap + Depresiasi/Transfer/Disposal, Laporan Keuangan), **Pembelian** (Invoice, Pembayaran Hutang, Retur, Laporan), **Gudang** (Adjustment, Cek Stok, Laporan), **Master** (Cabang, COA, Customer, Supplier, Mata Uang, Pajak). Uji form gagal/berhasil & approval pembayaran. | `roles/16_finance_manager/` | `[ ] BELUM` | - |
| **B11-02** | `Admin Keuangan` (`admin_keuangan@example.com`) | Dashboard Eksekutif, **Keuangan** (Permintaan Bayar, Kas & Bank, Transfer, Jurnal, Tutup Buku, COA, Aset Tetap, Laporan Keuangan), **Pembelian** (Invoice, Pembayaran Hutang, Retur, Laporan), **Gudang** & **Master** terkait. Uji input kas/bank, pembayaran hutang, dan permintaan bayar gagal/berhasil + batas delete (khusus Finance Manager). | `roles/17_admin_keuangan/` | `[ ] BELUM` | - |
| **B11-03** | `Accounting` (`accounting@example.com`) | Dashboard Eksekutif, **Keuangan** (Jurnal Manual, Buku Besar, Tutup Buku, COA, Kas & Bank, Aset Tetap & Depresiasi, Laporan Keuangan), **Pembelian** (Invoice, Pembayaran, Retur, Laporan), **Master** terkait. Uji jurnal manual tidak seimbang (gagal) vs seimbang (berhasil). | `roles/18_accounting/` | `[ ] BELUM` | - |
| **B11-04** | `Auditor` (`auditor@example.com`) | Dashboard Eksekutif (view), **Keuangan & Laporan** (Read-Only: hanya izin `view any`), **Pembelian** (Read-Only), **Gudang** (Read-Only), **Master** (Read-Only). Wajib mendokumentasikan tampilan read-only + bukti blokir `403` / tombol tambah-ubah-hapus tidak muncul saat mencoba mutasi data. | `roles/19_auditor/` | `[ ] BELUM` | - |

---

### BATCH 12 — Per-Role: Super Admin, Admin, IT Support & Audit Kelengkapan Akhir (4 Item)

| ID | Role / Tugas | Cakupan (`access_default_views.php` & `RoleSeeder.php`) | Folder Target | Status | Bukti & Verifikasi |
| :---: | :--- | :--- | :--- | :---: | :--- |
| **B12-01** | `Super Admin` (`superadmin@gmail.com`) | Dashboard Eksekutif + Akses penuh seluruh 11 grup modul termasuk Peran & Hak Akses dan Data Transfer Export/Import (sampling verifikasi paritas dengan `Owner` + profil akun Super Admin). | `roles/02_super_admin/` | `[ ] BELUM` | - |
| **B12-02** | `Admin` (`admin@example.com`) | Dashboard Eksekutif + seluruh modul operasional & Pengaturan (`Pengguna`, `Aturan Persetujuan`), **KECUALI** menu `Peran & Hak Akses` dan `Export/Import Excel/CSV` (khusus Owner/Super Admin). Wajib sertakan bukti pembatasan `403` pada `/pengaturan/peran` dan tidak adanya tombol Export/Import. | `roles/03_admin/` | `[ ] BELUM` | - |
| **B12-03** | `IT Support` (`it_support@example.com`) | Beranda Operasional, **Pengaturan** (`Pengguna`: tambah/ubah/toggle-active/reset-password — tanpa ubah Peran), **Master** (`Cabang`, `Gudang`, `Kategori`, `Armada`, `Mata Uang`, `Tarif Pajak`, `Satuan`). Uji form pengguna gagal & berhasil + bukti `403` pada modul transaksi keuangan/penjualan. | `roles/20_it_support/` | `[ ] BELUM` | - |
| **B12-04** | Audit Kelengkapan & Rekonsiliasi Akhir | Hitung total folder role (20), total modul & fitur, pastikan 0 item `[ ] BELUM`, 0 gambar korup/blank/error 500, seluruh form punya bukti `gagal` + `berhasil`, dan seluruh bukti terisi di dokumen ini. | `docs/tutorial-screenshots/` | `[ ] BELUM` | - |

---

## 5. LOG VERIFIKASI PER BATCH (DIISI SAAT EKSEKUSI)

> Bagian ini akan diisi secara berurutan setelah masing-masing batch dijalankan dan diverifikasi secara visual + log Playwright.

| Batch | Tanggal Eksekusi | Jumlah File PNG | Hasil Playwright / Status HTTP | Hasil Inspeksi Visual Gambar | Keputusan Verifikasi |
| :---: | :---: | :---: | :---: | :---: | :---: |
| Batch 0 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 1 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 2 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 3 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 4 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 5 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 6 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 7 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 8 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 9 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 10 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 11 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |
| Batch 12 | - | 0 | Belum dijalankan | Belum diperiksa | `PENDING` |

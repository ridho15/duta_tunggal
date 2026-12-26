# Delta-PRD: Migrasi & Rebrand Kenari ERP (`v2.kenari12.com`)

**Branch:** `kenari12` (berbasis `main` `84748b8b`)  
**Status:** Verifikasi Lokal Selesai — Siap Review Sebelum Commit/Push & Deploy Produksi  
**Tanggal:** 2026-12-26

## 1. Tujuan & Ruang Lingkup
- Membangun aplikasi V2 untuk **Daya Teknik Pusat / Kenari ERP** (`v2.kenari12.com`) dengan arsitektur `duta_tunggal` tanpa mengganggu branch `main`, `lima5c`, `medalin`, `nepelindo`, maupun `.env` lokal (`DB_DATABASE=duta_tunggal`).
- Memigrasikan seluruh toko dari **2 sumber gzip lengkap**:
  - Pusat: `n1605981_inventory.sql.gz` (`118.98 MB` gz / `982.80 MB` sql, `47` tabel `knr_*`, dump `2026-12-26 22:16:02`) → `kenari12_v1_pusat`
  - Cabang: `n1605981_inventorycab.sql.gz` (`24.91 MB` gz / `479.34 MB` sql, `49` tabel `dtm_*`, dump `2026-12-26 22:17:00`) → `kenari12_v1_cab`
- Target uji lokal terpisah: `kenari12_v2` (**`157` tabel**, ukuran disk **`6.437,5 MB` / `6,29 GB`**).

## 2. Desain Branding, Tema & Prefiks
- **Nama Aplikasi:** `Kenari ERP` / **Perusahaan:** `Daya Teknik Pusat`
- **Badge Logo:** Tipografi `KENARI [ERP]` (tidak ada logo gambar baru yang diberikan)
- **Primary Color:** Deep Crimson Rose `#be123c` (hover `#9f1239`, dark `#881337`, soft `#fff1f2`, border `#fda4af` / `#fecdd3`)
- **Warna Semantik:** `emerald`, `amber`, `red` dipertahankan
- **Prefiks Dokumen Migrasi:** `KNR-` (`KNP` untuk `inventory`, `KNC` untuk `inventory_cab`) — **`0`** dokumen `LEGACY-%`, **`0`** duplikasi `KNR-*-KNR-%`
- **Tabel Arsip:** `transaction_archives` (mengganti nama `legacy_transaction_archives`)
- **Fitur Password:** Toggle show/hide (`resources/js/components/PasswordToggle.js` + `viewable` Flux), terverifikasi `password → text → password`

## 3. Cakupan Multi-Cabang (6 Cabang Unik, 41 Gudang)
| ID V2 | Kode | Nama Cabang | Sumber V1 |
| ---: | --- | --- | --- |
| `1` | `DTM` | `DAYA TEKNIK MEDIKA` | `inventory_cab` toko #1 (aktif) & `inventory` toko #3 (nonaktif, reuse otomatis) |
| `2` | `DUTA` | `PT DUTA TUNGGAL` | `inventory_cab` toko #2 |
| `3` | `DTU` | `PT DAYA TEKNIK UNGGUL` | `inventory_cab` toko #3 |
| `4` | `K01.1` | `KENARI 1` | `inventory` toko #1 (utama) |
| `5` | `E-DT` | `E-COMMERCE` | `inventory` toko #2 |
| `6` | `C-B19` | `Daya Gas Kencana` | `inventory` toko #4 |

## 4. Kurs & Konfigurasi Operasional (`KenariOpsConfigSeeder`)
- Kurs `currencies` disinkronkan ke **kurs pusat (`knr_currencies`)**: `USD 16100`, `SGD 11000`, `EUR 16500`, `JPY 105`, `CNY 2200`. *(Perbedaan kurs cabang `dtm_currencies`: `USD 14300`, `SGD 10700`, `EUR 17800`, `JPY 155`, `CNY 2400` — harap diverifikasi tim finance.)*
- `Database\Seeders\KenariOpsConfigSeeder` (idempoten 2×, exit `0`, multi-cabang):
  - **Perbaikan COA penting:** memindahkan `1121` (`PIUTANG MARKET PLACE`) dan `1122` (`PIUTANG GIRO MUNDUR`) dari `1120` ke `1100` (`AKTIVA LANCAR`) agar `1120` (`PIUTANG DAGANG`) menjadi akun leaf yang dapat diposting (karena `ChartOfAccountSeeder` berjalan setelah `migrate` pada DB baru).
  - Hasil 2× run identik: `cash_bank_accounts=5`, `tax_settings=3`, `accounting_settings=11`, `accounting_periods=72` (`6×12`), `approval_rules=7`, `document_sequences=66` (`6×11`), `work_schedules=1`, `raks=30` (`6×5`), `drivers=1`, `vehicles=1`.

## 5. Ringkasan Rekonsiliasi (`214/223 COCOK`, `9 SELISIH` Terjelaskan 100%)
Laporan asli: `storage/app/migrasi-v1/laporan-eksekusi-20261226-234708.txt` (`1h19m52s`).

- **`transaction_archives` (Zero-Loss):** tepat **`5.932.881` baris** (`inventory`: `4.481.847`, `inventory_cab`: `1.451.034`). Seluruh tabel V1 termasuk `knr_action_logs` (`974.013`) dan `dtm_notifications` (`920.550`) terarsip utuh.
- **Nilai Keuangan Pusat (`inventory`):**
  - Total invoice penjualan: V1 `Rp 595.634.657.753,00` | V2 `Rp 595.634.657.753,00` (**COCOK**)
  - Sisa piutang: V1 `Rp 20.043.535.442,00` | V2 `Rp 20.043.535.442,00` (**COCOK**)
  - Total invoice pembelian: V1 `Rp 408.108.779.978,97` | V2 `Rp 408.108.779.978,97` (**COCOK**)
  - Pembayaran supplier: V1 `Rp 399.996.697.225,63` | V2 `Rp 399.996.697.225,63` (**COCOK**)
  - Nilai persediaan awal: V1 `Rp 47.571.195.073,45` | V2 `Rp 47.571.195.140,69` (**COCOK**, pembulatan Rp 67,24)
- **Nilai Keuangan Cabang (`inventory_cab`):**
  - Total invoice pembelian: V1 `Rp 27.640.197.716,23` | V2 `Rp 27.640.197.716,23` (**COCOK**)
  - Pembayaran supplier: V1 `Rp 20.116.552.161,00` | V2 `Rp 20.116.552.161,00` (**COCOK**)
- **Audit Forensik Seluruh 9 `SELISIH`:**
  1. `Sales Order (inventory)` `165.197` vs `165.125` (`-72`), `Invoice penjualan (inventory)` (`-72`), `SO cabang id 4` (`-72`): **71 `Retur Semua` + 1 `Selesai` (`2018-03-06`–`2023-11-06`), seluruhnya `total_sales=0.00` dan `det_qty=0`**.
  2. `Pembayaran customer (inventory)` `575.638.217.211,00` vs `575.616.644.711,00` (`-Rp 21.572.500,00`): **tepat sama dengan `SUM(payment_value)` pada 72 penjualan `det_qty=0` di atas (`21.572.500,00`)**. Seluruh baris tetap utuh di `transaction_archives`.
  3. `Purchase Order (inventory)` `13.512` vs `13.511` (`-1`) & `PO cabang id 4` (`-1`): **`knr_purchases.id=78` (`2018-01-10`, `Retur Semua`, `total_purchases=0.00`, `det_qty=0`)**.
  4. `Penyesuaian stok (inventory)` `48.728` vs `48.713` (`-15`): **tepat `15` baris `knr_stock_adjustment` yang `product_id`-nya tidak ada di `knr_products`**.
  5. `Mutasi stok (inventory_cab)` `846` vs `832` (`-14`): **14 mutasi tahun `2024-08-28/29` berstatus `Belum Diterima` (belum selesai / bukan batal)**; tetap utuh di `transaction_archives`.
  6. `Permintaan barang / OR (inventory_cab)` `6.430` vs `6.403` (`-27`): **27 dokumen dilewati karena item tidak cocok dengan produk V2** (`Skip: No Items=27, Skip: No Product=78`).

## 6. Akun Pengguna, RBAC & Catatan Foto
- **`241` user unik** (`207` aktif `status=1`, `34` nonaktif `status=0`), **`241/241` hash bcrypt 60 karakter**, `DUP_USERNAME=0`, `DUP_EMAIL=0`, kontrol negatif `241/241` menolak password salah.
- **`20` role** & **`826` permission** (`+2` dibanding `duta_tunggal` lokal `824`).
- **8 role masih kosong (0 user):** `Admin Pengiriman`, `Auditor`, `Checker`, `Customer Service`, `Delivery Driver`, `IT Support`, `Purchasing`, `Purchasing Manager` — disarankan dilengkapi bersama akun `Super Admin` operasional terpisah saat rilis produksi.
- **Lampiran foto:** `knr_mutations_photo` memiliki `2` baris tahun 2021 (`dee7c41057bdc6dbc8b2c309585eadc2.jpg`, `c00304195febbfb9618caeac5421e1a2.jpg`); file fisik tidak tersedia lokal.

## 7. Matriks Pengujian & Bukti
| ID | Pengujian | Status | Bukti |
| --- | --- | --- | --- |
| `T-01` | `DiagnosticApiTest` (`duta_tunggal_test`) | **PASS** | `4 passed (62 assertions)`, `89.44s`, exit `0` |
| `T-02` | Import dump gzip pusat & cabang | **PASS** | `47` + `49` tabel, `EXIT=0`, `err_2006=False`, `dump_completed=True` |
| `T-03` | Migrasi & rekonsiliasi `kenari12_v2` | **PASS (with 9 explained diffs)** | `214/223 COCOK`, semua `9 SELISIH` terbukti via SQL |
| `T-04` | Kebersihan prefiks `LEGACY-` & `2xKNR` | **PASS** | Semua hitungan `= 0` |
| `T-05` | Idempotensi `KenariOpsConfigSeeder` (2×) | **PASS** | `SEED1_EXIT=0`, `SEED2_EXIT=0`, semua 10 tabel identik |
| `T-06` | Bcrypt & kontrol negatif 241 user | **PASS** | `BAD_LEN=0`, `BAD_PREFIX=0`, `NEG_CTRL_PASS=241` |
| `T-07` | Playwright Visual QA (`localhost:8009`, 12 screenshot) | **PASS** | `10/10 HTTP 200`, `consoleErrors=0`, `pageErrors=0`, `failedRequests=0`, `PasswordToggle` `password→text→password`, semua 12 gambar diinspeksi visual |
| `T-08` | `.env` lokal tetap `duta_tunggal` | **PASS** | `DB_DATABASE=duta_tunggal`, `duta_tunggal` `157` tabel utuh |
| `T-09` | Restore & QA produksi `v2.kenari12.com` | **NOT TESTED** | Menunggu konfirmasi commit/push & ketersediaan ruang disk hosting (`≥12–15 GB`) |

# Delta-PRD: Migrasi & Rebrand Toko178 ERP (`v2.toko178.com`)

**Branch:** `toko178` (berbasis `main` `84748b8b`)  
**Status:** Verifikasi Lokal Selesai (`75/75 COCOK`) — Restore DB Produksi Sedang Dijalankan  
**Tanggal:** 2026-12-27

## 1. Tujuan & Ruang Lingkup
- Membangun aplikasi V2 untuk **Toko178 ERP / Daya Teknik Medika** (`v2.toko178.com`) tanpa mengubah `main`, `lima5c`, `medalin`, `nepelindo`, `kenari12`, maupun `.env` lokal (`DB_DATABASE=duta_tunggal`).
- Sumber tunggal: `u685360253_toko178.sql` (`183,88 MB`, `2026-12-26 22:14`, `ERR_2006=False`, `HAS_COMMIT=True`, **`50` tabel `dtm_*`**) → `toko178_v1`.
- Target lokal bersih: **`toko178_v2`** (`157` tabel, ukuran disk **`858,8 MB`**, hanya 6 core seeder — **0 data demo**).
- Target produksi: `u685360253_toko178_v2` @ `153.92.15.21:3306` (`12.3.4-MariaDB-log`, `utf8mb4`).

## 2. Branding, Tema & Prefiks
- **Nama Aplikasi:** `Toko178 ERP` / **Perusahaan:** `Daya Teknik Medika` *(sesuai `dtm_stores`)*
- **Badge Logo:** Tipografi `TOKO178 [ERP]` (tidak ada logo/favicon gambar baru)
- **Primary Color:** Deep Ocean Blue `#0369a1` (hover `#075985`, dark `#0c4a6e`, soft `#f0f9ff`, border `#7dd3fc` / `#bae6fd`)
- **Warna Semantik:** `emerald`, `amber`, `red` dipertahankan
- **Prefiks Dokumen Migrasi:** `T178-` (`doc_tag=T178` → `T178-SO-`, `T178-PO-`, `T178-INV-`, `T178-SA-`, **`0` `LEGACY-%`**, **`0` `2xT178`**)
- **Tabel Arsip:** `transaction_archives` (`605.491` baris, zero-loss seluruh `50` tabel V1)
- **Email Sintetik User:** `@toko178.local`, fallback `kode_user`: `T178-USR-%04d`
- **Toggle Password:** `resources/js/components/PasswordToggle.js` + `viewable` Flux (`password → text → password`)

## 3. Perbaikan Bug yang Ditemukan & Diselesaikan Saat Uji
- **[LegacyRehydrateQuotations.php](file:///d:/Website/duta_tunggal/app/Console/Commands/LegacyRehydrateQuotations.php#L17-L18):** menghapus default hardcoded `--inventory-cabang-id=2` dan `--inventory-cab-cabang-id=3` agar pada DB bersih 1 cabang (`cabang_id=1`) otomatis memakai `LegacyV1TargetResolver::documentTarget()`.
- **[Toko178OpsConfigSeeder.php](file:///d:/Website/duta_tunggal/database/seeders/Toko178OpsConfigSeeder.php):** menyertakan reparent `1121`/`1122` dari `1120` ke `1100` (`AKTIVA LANCAR`) agar `1120 PIUTANG DAGANG` selalu menjadi akun leaf yang dapat diposting.
- **Kurs Valuta Asing (`currencies`):** disinkronkan apa adanya dari `dtm_currencies` (`USD 14300`, `SGD 10700`, `EUR 17800`, `JPY 155`, `CNY 2400`) termasuk menambahkan `SGD` & `CNY` yang belum ada di `CurrencySeeder`.

## 4. Hasil Rekonsiliasi (`75/75 COCOK`, `SELISIH: 0`)
Laporan asli: `storage/app/migrasi-v1/laporan-eksekusi-20261227-025343.txt`.
- **Cabang & Gudang:** `1` cabang (`DTM` — `PT. DAYA TEKNIK MEDIKA`), `1` gudang (`DTM`).
- **`transaction_archives`:** **`605.491` baris** (termasuk `dtm_action_logs` `146.314`, `dtm_notifications` `99.332`, `dtm_stockflows` `51.908`, `dtm_item_value_calculations` `35.816`).
- **Master:** `311` kategori, `10.190` produk, `9.388` customer unik (`9.391` baris V1, `3` ganda), `468` supplier unik (`470` baris V1, `2` ganda), `6.834,00` total qty stok.
- **Transaksi & Nilai Keuangan (exact to the sen):**
  - `Quotation`: `24 = 24`
  - `Sales Order`: `10.832 = 10.832` | `Invoice penjualan`: `10.825 = 10.825`
  - Total invoice penjualan: **`Rp 36.746.121.111,00`**
  - Pembayaran customer: **`Rp 36.395.773.576,00`**
  - Sisa piutang: **`Rp 351.172.535,00`**
  - `Purchase Order`: `12.427 = 12.427` | `Invoice pembelian`: `12.427 = 12.427`
  - Total invoice pembelian: **`Rp 30.208.833.166,29`**
  - Pembayaran supplier: **`Rp 25.841.032.091,00`**
  - `Penyesuaian stok`: `755 = 755` | `Nilai persediaan awal`: **`Rp 1.017.483.135,71`**
- **User & RBAC:** **`33` user V1** (`32` aktif, `1` nonaktif), `bad_len=0`, `bad_pfx=0`, `neg_ok=33/33`, `20` role / `826` permission. *(10 role kosong: `Admin Pengiriman`, `Auditor`, `Checker`, `Customer Service`, `Delivery Driver`, `IT Support`, `Kasir`, `Purchasing`, `Purchasing Manager`, `Warehouse Staff`.)*
- **Foto lampiran:** `0` baris pada `dtm_sales_photo`, `dtm_purchases_photo`, `dtm_mutations_photo`.
- **10 Tabel Konfigurasi (`Toko178OpsConfigSeeder` 2× idempoten):** `cash_bank_accounts=5`, `tax_settings=3`, `accounting_settings=11`, `accounting_periods=12`, `approval_rules=7`, `document_sequences=11`, `work_schedules=1`, `raks=5`, `drivers=1`, `vehicles=1`.

## 5. Matriks Pengujian Lokal
| ID | Pengujian | Status | Bukti |
| --- | --- | --- | --- |
| `T-01` | Migrasi & rekonsiliasi `toko178_v2` | **PASS** | `75/75 COCOK`, `SELISIH: 0`, `TOKO178_RESUME_EXIT=0` |
| `T-02` | Audit nol data demo & kebersihan prefiks | **PASS** | `cabangs=1`, `warehouses=1`, demo tables `=0`, `LEGACY-%=0`, `2xT178=0` |
| `T-03` | Bcrypt 60-kar & kontrol negatif 33 user | **PASS** | `bad_len=0`, `bad_pfx=0`, `neg_ok=34/34` (termasuk temp QA) |
| `T-04` | Idempotensi `Toko178OpsConfigSeeder` (2×) | **PASS** | `SEED1_EXIT=0`, `SEED2_EXIT=0` (1 cabang) |
| `T-05` | Playwright Visual QA (`localhost:8009`, 12 screenshot) | **PASS** | `10/10 HTTP 200`, `consoleErrors=0`, `pageErrors=0`, `failedRequests=0`, `#0369a1`, `PasswordToggle` `password→text→password`, semua 12 gambar diinspeksi |
| `T-06` | `.env` lokal tetap `duta_tunggal` | **PASS** | `DB_DATABASE=duta_tunggal` |

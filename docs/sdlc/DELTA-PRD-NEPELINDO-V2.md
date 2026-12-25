# Delta-PRD: Nepelindo ERP v2 (`nepelindov2.kenari12.com`)

**Branch:** `nepelindo` (base: `medalin` `ea106a5c`, seluruh 4 berkas khusus Medalin telah dihapus pada `64762ffb`)  
**Aplikasi:** `Nepelindo ERP` (`Duta Nepelindo Abadi`, kode cabang `DNA19A`)  
**Domain target:** `https://nepelindov2.kenari12.com`  
**Tema:** Deep Terracotta / Burnt Orange (`#c2410c` primary, `#9a3412` hover, `#7c2d12` dark, `#fff7ed` soft bg, `#fdba74`/`#fed7aa` border)  
**Status warna semantik:** Dipertahankan standar (`emerald` sukses, `amber` peringatan, `red`/`rose` gagal/terlambat)

## 1. Sumber Data & Arsitektur Migrasi (Nol Kehilangan Data)
| Sumber | Berkas SQL | DB Lokal Uji | Perlakuan di `nepelindo_v2` |
|---|---|---|---|
| `nepelindo` | `n1605981_nepelindo_cab.sql` (`7.25 MB`, 52 tabel: `49 dtm_*` + `3 bak_20261006_dtm_*`) | `nepelindo_v1` | **Aktif + Arsip:** master, stok, transaksi, akun user, dan seluruh 52 tabel (termasuk 3 `bak_20261006_dtm_*`) diarsipkan ke `transaction_archives`. |
| `nepelindo_old` | `n1605981_nepelindo.sql` (`2.77 MB`, 47 tabel `knr_*`, snapshot lama 3–5 Okt 2026) | `nepelindo_old_v1` | **Arsip-saja (`--arsip-saja`):** disimpan utuh ke `transaction_archives` tanpa mencampur produk lama, transaksi uji `SL20261005-MURC`, atau `knr_funds` 2018 ke tabel aktif. |

## 2. Branding & Prefiks Dokumen
- Nama aplikasi: `Nepelindo ERP` (tanpa berkas logo gambar baru; header & login menggunakan badge tipografi `NEPELINDO [ERP]`).
- Nama perusahaan: `Duta Nepelindo Abadi`.
- Alamat: `Plaza Kenari Mas Lt. Ground Blok C no.019A, Jl. Kramat Raya No.101, Paseban, Senen, Jakarta Pusat`.
- Telepon/WA: `+62 858-7900-5559` | Email: `DutaNepelKenari@gmail.com`.
- Prefiks dokumen hasil migrasi: **`NPL-`** (tanpa kata `LEGACY` dan tanpa prefiks dobel `NPL-SO-NPL-`). Guard `Invoice::migratedNumberPrefixes()` mendukung `NPL-`, `MDL-`, `LEGACY-`.
- Email sintetik user tanpa email valid: `@nepelindo.local` (login wajib memakai `username`).

## 3. Hasil Verifikasi Lokal (`nepelindo_v2`)
- **Build & Lint:** `npm run build` exit `0` (`app-BKXttRsh.css` `232.53 kB`, `app-bZHsGfUL.js` `402.85 kB`), `php -l` 10 berkas exit `0` (`0` error).
- **Migrasi & Rekonsiliasi (`laporan-eksekusi-20261226-034504.txt`):** exit `0`, **`124/124 COCOK`** (`0` selisih).
  - Arsip `transaction_archives`: **`80,049` baris** (`nepelindo`: `31` tabel berisi data = `48,136` baris; `nepelindo_old`: `16` tabel berisi data = `31,913` baris).
  - Master: `43` customer, `429` supplier, `8,842` produk (`8,837` cocok kategori V1 + `5` masuk `Legacy Uncategorized`).
  - Stok: `1,038.00` unit (`store#1`), nilai saldo awal `Rp 33.213.275,10` (`COCOK`).
  - Penjualan: `85` SO, `84` Invoice (`Rp 81.600.500,00`), pembayaran customer `Rp 80.854.000,00`, sisa piutang `Rp 746.500,00`.
  - Pembelian: `97` PO, qty diterima `2,227.00`, `81` Invoice (`Rp 76.393.147,00`), pembayaran supplier `Rp 3.327.797,00`.
  - Prefiks: `LEGACY-% = 0`, `NPL-SO-NPL-% = 0`.
- **Auth 8 Akun V1:** `8/8` valid bcrypt `$2y$10$` (`60` karakter), negative control `8/8` ditolak, round-trip `PASS`. *(Catatan: user `#4 dnaadmin` memiliki email dummy `-@gmail.com` di V1 sehingga lolos filter email PHP — disarankan login via `username` dan perbarui emailnya di V2.)*
- **Automated Test:** `tests/Feature/DiagnosticApiTest.php` pada `duta_tunggal_test` → `4 passed (62 assertions)`.
- **Playwright Visual QA (`http://localhost:8009`):** `8/8 HTTP 200` bersih, `consoleErrors=0`, `pageErrors=0`, `failedRequests=0`, `brokenImgs=0`, login button `rgb(194, 65, 12)` (`#c2410c`), seluruh 9 screenshot telah diinspeksi visual.

## 4. Catatan Tindak Lanjut
- `3` supplier V1 bertanda `store_type=cabang` diimpor sebagai supplier biasa — pastikan alur pembelian antar cabang di V2.
- `1,067` produk memiliki HPP `0` di V1; `420` supplier tanpa NPWP, `106` tanpa alamat, `119` tanpa telepon/HP.
- `8` PO V1 memiliki tanggal bayar lebih akhir dari tanggal lunas di data V1 (dibawa apa adanya).
- `1` catatan kecil UI (`05-po.png`): kolom `Aksi` sedikit terpotong di tepi kanan pada lebar `1440px` (ikut tata letak dasar ERP).
- File `6d88cb385d4994ceb807992fc59bd08e.jpg` (kop faktur lama) perlu diunggah ulang bila masih dipakai.

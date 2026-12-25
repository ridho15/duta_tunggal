# Delta-PRD: Branch `medalin` — `v2.medalin.co.id` (Starmed ERP / Deep Medical Teal)

**Tanggal:** 2026-12-26  
**Branch:** `medalin` (berawal langsung dari **`main` `84748b8b`**, terpisah dari `lima5c` `bd327e6f`)  
**Sumber V1:** `C:\Users\ralam\Downloads\u690598700_starmed.sql` (`173,56 MB`, 49 tabel `stm_*`)  
**Database Lokal Uji:** sumber `starmed_v1` → target `medalin_v2` (database `duta_tunggal`, `limac_v1`, & `lima5c_v2` tidak disentuh)  
**Dokumen Lima5C:** Tidak ada di branch `medalin` (tetap utuh di branch `lima5c`).

## Tujuan Terukur & Kriteria Selesai

| ID | Tujuan | Kriteria Terbukti |
|---|---|---|
| M-1 | Tema primary **Deep Medical Teal** (`#0f766e`), status semantik tetap | `tailwind.config.js`, `resources/css/app.css`, 3.609 hex hijau brand → Teal; `flash.blade.php` sukses tetap `emerald-*`. `npm run build` exit 0 + screenshot visual. |
| M-2 | Branding **Starmed / PT. Starmed Tunggal Indonesia** (`v2.medalin.co.id`) | 300 teks Duta Tunggal diganti + logo `public/logo_starmed.png` (dipotong bersih transparan dari gambar resmi). |
| M-3 | Sumber `medalin` (`prefix: stm`, `doc_tag: MDL`), tabel `transaction_archives`, prefiks bersih `MDL-` (tanpa kata `LEGACY` dan tanpa dobel `MDL-SO-MDL-`) | `config/legacy.php`, migrasi rename `legacy_transaction_archives` → `transaction_archives`, `LegacyV1MigrationService::docNumberPrefix()`, `Invoice::isMigratedNumber()`. |
| M-4 | Migrasi utuh **49/49 tabel `stm_*`** + **36 user (`stm_users` + 18 `stm_levels`)** + sinkronisasi kurs (`USD 15.600`, `SGD 10.700`, `EUR 17.800`, `JPY 155`, `CNY 2.400`) | Rekonsiliasi langsung `starmed_v1` vs `medalin_v2`: 49/49 tabel arsip cocok, stok semua gudang cocok, seluruh nilai keuangan cocok, 36/36 username ada. |
| M-5 | `.env` lokal tetap `duta_tunggal`, branch `main` & `lima5c` tetap utuh | Verifikasi `.env`, `git show-ref --heads`, dan Playwright 8 halaman + inspeksi visual. |

**Non-Goals:**
- Tidak mengubah branch `main` atau `lima5c`.
- Tidak mengubah database `duta_tunggal`, `limac_v1`, atau `lima5c_v2`.
- Tidak menyentuh server produksi `v2.medalin.co.id` pada sesi ini.

# Delta-PRD: Branch `lima5c` — `v2.lima5c.com` (Slate Theme, Branding Lima5C, Migrasi Utuh `limac_v1` → `lima5c_v2`)

**Tanggal:** 2026-12-25  
**Branch:** `lima5c` (dasar commit `84748b8b`, terpisah dari `main`)  
**Sumber V1:** `C:\Users\ralam\Downloads\u611892851_limac.sql` (`374.370.573` bytes, 50 tabel `dtm_*`)  
**Database Lokal Uji:** sumber `limac_v1` → target `lima5c_v2` (database `duta_tunggal` tidak disentuh)

---

## 1. Tujuan Terukur & Kriteria Selesai

| ID | Tujuan | Kriteria Selesai Terbukti |
|---|---|---|
| G-1 | Warna utama (primary) berubah menjadi **Slate Abu-Abu** hanya di branch `lima5c`, warna status semantik tetap | `tailwind.config.js`, `resources/css/app.css`, dan semua hex hijau brand (`#15803d`, `#14532d`, `#166534`, `#f0fdf4`, `#86efac`, `#bbf7d0`, `#16a34a`, `#ecfdf3`) terganti ke palet Slate (`#334155`, `#1e293b`, `#475569`, `#f8fafc`, `#cbd5e1`, `#e2e8f0`, `#f1f5f9`). `green/emerald`, `amber`, `red` semantik status tetap. `npm run build` exit 0 + screenshot UI diperiksa visual. |
| G-2 | Branding berubah ke **Lima5C / PT Daya Teknik Unggul** | 300 kemunculan teks `Duta Tunggal`/`dutatunggal`/`duta_tunggal` di `resources/views/` diganti sesuai konteks ke `Lima5C` / `PT Daya Teknik Unggul` tanpa merusak kode/route/CSS. Logo `logo_duta_tunggal.png` di layout/auth diganti wordmark tipografis **Lima5C** (tidak ada file logo baru dari pemilik). |
| G-3 | Sumber migrasi `limac` terdaftar & arsip **tanpa label "legacy"** | `config/legacy.php` memiliki sumber `limac` (`prefix: dtm`, `doc_tag: LMC`). Tabel arsip di-rename menjadi `transaction_archives` via migrasi aman (reversible). Prefiks dokumen hasil migrasi memakai **`V1-`** (atau **`LMC-`** sesuai `LEGACY_DOC_PREFIX`, default `LMC-` untuk Lima5C), dan 6 guard bisnis (`Invoice`, `CreditExposure`, `CreditValidationService`, `ReceivableController`, `CustomerController`, `DiagnosticController`) tetap bekerja untuk `LEGACY-%` maupun `LMC-%`. |
| G-4 | Migrasi utuh 100% dari `limac_v1` → `lima5c_v2` tanpa data hilang | **50/50 tabel** (termasuk `dtm_action_logs` & `dtm_notifications`) terarsip lengkap ke `transaction_archives`. Rekonsiliasi `V1 vs V2` seluruh baris = `COCOK` (0 selisih). |
| G-5 | Migrasi **119 user** `dtm_users` & siap login di V2 | Semua 119 user (`97 Aktif`, `22 Tidak Aktif`) dimigrasi ke `users` + mapping peran (`dtm_levels` → role V2) + penanganan email kosong (94 user aktif tanpa email tetap bisa login lewat `username`). Password 53-char bcrypt body diberi prefix `$2y$10$` (perlu catatan verifikasi dengan password sampel asli bila tersedia; **jangan** diklaim cocok sebelum diuji dengan password nyata). Verifikasi login E2E Playwright memakai akun uji sementara. |
| G-6 | Kesiapan akses foto/lampiran tanpa setting rumit | `dtm_sales_photo`, `dtm_purchases_photo`, `dtm_mutations_photo` = 0 baris di SQL. `dtm_stock_modification` = 19 nama file CSV (terarsip). Jalur `storage/app/public` & symlink `public/storage` diverifikasi; UI menangani file lampiran yang tidak ada di disk dengan pesan ramah (bukan broken link/500). |
| G-7 | `.env` lokal kembali ke `duta_tunggal` + panduan deploy `v2.lima5c.com` | Bukti `.env` kembali menunjuk `DB_DATABASE=duta_tunggal`, `duta_tunggal` utuh, `lima5c_v2` & `limac_v1` tetap ada untuk inspeksi. Panduan deploy lengkap di `docs/ops/DEPLOY-LIMA5C-V2.md`. |

**Non-Goals:**
- Tidak mengubah branch `main`.
- Tidak mengubah data atau skema database lokal `duta_tunggal`.
- Tidak menyentuh server produksi `v2.lima5c.com` pada sesi ini.
- Tidak menghapus / melewati tabel log besar (`dtm_action_logs`, `dtm_notifications`).
- Tidak meng-commit `.env`, kredensial, atau file untracked `docs/panduan/Panduan_End_to_End_Aset_Tetap_ERP_Duta_Tunggal.pdf`.

---

## 2. Arsitektur & Alur Data

```mermaid
flowchart LR
    SQL["u611892851_limac.sql (357 MB, 50 tabel dtm_*)"] --> V1["MySQL: limac_v1"]
    V1 --> CMD["php artisan legacy:migrasi-v1 --sumber=limac --execute"]
    CMD --> M["Master V2 (cabang DTU, 13 gudang, kategori, customer, supplier, produk, stok awal)"]
    CMD --> A["transaction_archives (50/50 tabel termasuk action_logs & notifications)"]
    CMD --> D["Dokumen V2 (prefiks LMC-*, tanpa jurnal otomatis)"]
    CMD --> U["users + roles (119 user dari dtm_users + dtm_levels)"]
    M & A & D & U --> REC["Rekonsiliasi V1 vs V2 (0 selisih)"]
```

---

## 3. Rencana Tahap & Rollback

1. **S1 — DB & Skema Lokal:** Buat `limac_v1` (import dump), buat `lima5c_v2`, backup `.env`, jalankan migrasi skema V2. *Rollback:* `DROP DATABASE limac_v1; DROP DATABASE lima5c_v2;` + pulihkan `.env`.
2. **S2 — Slate Theme & Branding Lima5C:** Update `tailwind.config.js`, `resources/css/app.css`, Blade hex hijau brand → Slate, wordmark Lima5C, dan teks `Duta Tunggal` → `Lima5C` / `PT Daya Teknik Unggul`. *Rollback:* `git checkout --`.
3. **S3 — Pipeline `limac`, Rename Archive (`transaction_archives`), Prefiks `LMC-`, User Migration:** Update `config/legacy.php`, migrasi rename `legacy_transaction_archives` → `transaction_archives`, `LegacyTransactionArchiveService`, `LegacyV1MigrationService`, rehydrators, 6 guard bisnis, dan command `LegacyImportUsers` (terintegrasi ke `legacy:migrasi-v1`).
4. **S4 — Eksekusi Migrasi & Rekonsiliasi:** Jalankan preflight (`dry-run`), lalu `--execute` ke `lima5c_v2`. Verifikasi seluruh tabel `V1 vs V2` = `COCOK`.
5. **S5 — Build, Uji & Visual QA:** `npm run build`, unit/feature tests terkait, uji server lokal `lima5c_v2`, login + navigasi + screenshot Playwright diperiksa visual, audit console/network errors.
6. **S6 — Pulihkan `.env` & Panduan Deploy:** Kembalikan `.env` ke `duta_tunggal`, verifikasi `duta_tunggal` tidak berubah, susun `docs/ops/DEPLOY-LIMA5C-V2.md`, laporan QA berbasis bukti.

---

## 4. Security & Data Gate (Ringkas)

- **SEC-01/02 (Auth & SQL):** Parameterized queries; server-side auth & Spatie role mapping tetap aktif. Password user tidak pernah dicetak di log atau laporan.
- **SEC-03/04 (Secrets & PII):** `.env` tidak pernah dicetak/di-commit. Laporan migrasi/QA hanya memuat hitungan agregat, bukan email/hash/nomor telepon user asli.
- **SEC-05 (Zero Data Loss):** Tabel `transaction_archives` menyimpan seluruh baris `50/50` tabel V1. `dtm_users.password` dimigrasi langsung ke `users.password` (dan di arsip `transaction_archives` tetap disensor `[tidak disalin]` agar tidak ada duplikasi hash sensitif).
- **SEC-06 (No Happy Path):** Penanganan email kosong (nullable/unique), username duplikat, non-UTF-8 (`__base64`), idempotensi (`upsert`), file lampiran hilang.

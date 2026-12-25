# Panduan Deploy Produksi — `nepelindov2.kenari12.com`

## 1. Prasyarat Server & Environment
- Branch Git: `nepelindo`
- Domain: `https://nepelindov2.kenari12.com` (DocumentRoot → `public/`)
- PHP `8.2+` / `8.4`, MySQL / MariaDB `10.11+` atau `12.x`, Composer, Node.js (atau upload hasil `public/build/`).
- Berkas `.env` produksi (jangan pernah di-commit ke Git):
  ```env
  APP_NAME="Nepelindo ERP"
  APP_ENV=production
  APP_DEBUG=false
  DEBUGBAR_ENABLED=false
  APP_URL=https://nepelindov2.kenari12.com
  APP_TIMEZONE=Asia/Jakarta

  DB_CONNECTION=mysql
  DB_HOST=<HOST_DB_PRODUKSI>
  DB_PORT=3306
  DB_DATABASE=<NAMA_DB_NEPELINDO_V2>
  DB_USERNAME=<USER_DB_PRODUKSI>
  DB_PASSWORD=<PASSWORD_DB_PRODUKSI>

  LEGACY_V1_DOC_PREFIX=NPL-
  LEGACY_V1_NEPELINDO_DB=<DB_NEPELINDO_CAB_V1>
  LEGACY_V1_NEPELINDO_OLD_DB=<DB_NEPELINDO_OLD_V1>
  ```

## 2. Langkah Deploy Aplikasi
```bash
git clone -b nepelindo <REPO_URL> .
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan key:generate --force
php artisan cache:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan storage:link
```

## 3. Migrasi Database (Pilih Salah Satu)
- **Opsi A (Direkomendasikan — upload dari `nepelindo_v2` lokal terverifikasi):**
  1. Dump UTF-8 murni tanpa password di repo: `mysqldump -u root --default-character-set=utf8mb4 --single-transaction --routines --triggers nepelindo_v2 --result-file=nepelindo_v2.sql`
  2. Import ke DB produksi kosong (untuk tabel `transaction_archives` ~`80,049` baris relatif kecil dan cepat).
  3. Verifikasi `157` tabel dan `80,049` baris `transaction_archives`.
- **Opsi B (Migrasi ulang langsung di server bila kedua DB V1 dimuat di MySQL yang sama):**
  ```bash
  php artisan cache:clear
  php artisan migrate --force
  php artisan db:seed --class=PermissionSeeder --force
  php artisan db:seed --class=RoleSeeder --force
  php artisan db:seed --class=CurrencySeeder --force
  php artisan db:seed --class=ChartOfAccountSeeder --force
  php artisan db:seed --class=ManufacturingCoaSeeder --force
  php artisan db:seed --class=HppSeeder --force
  # Sinkronkan kurs dari dtm_currencies (kolom to_rupiah) dan company_email di app_settings ke DutaNepelKenari@gmail.com
  php artisan legacy:migrasi-v1 --sumber=nepelindo --arsip-saja=nepelindo_old
  php artisan legacy:migrasi-v1 --sumber=nepelindo --arsip-saja=nepelindo_old --execute
  ```

## 4. Checklist Sebelum Operasional
1. Buat akun Super Admin operasional produksi dan rotasi seluruh password setelah QA.
2. Pastikan `APP_ENV=production`, `APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`, `APP_TIMEZONE=Asia/Jakarta`.
3. Lengkapi tabel konfigurasi operasional (`cash_bank_accounts`, `tax_settings`, `accounting_settings`, `accounting_periods`, `approval_rules`, `document_sequences`, `work_schedules`, `drivers`, `vehicles`, `raks`).
4. Perbarui email user `dnaadmin` (saat ini `-@gmail.com` dari V1) dan informasikan `4` user beremail `@nepelindo.local` (`owner`, `TinaAdmin`, `dnagudang`, `ridho`) untuk login menggunakan `username`.
5. Tetapkan user untuk peran yang belum terisi (`Owner`, `Accounting`, `Finance Manager`, `Warehouse Staff`, `Purchasing`, dll.) sesuai struktur tim Nepelindo.
6. Jalankan QA live read-only setelah deploy sebelum serah terima operasional.

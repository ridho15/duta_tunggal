# Panduan Deployment `v2.medalin.co.id` (Branch `medalin` — Starmed ERP)

Panduan ini menyiapkan **Starmed ERP (`PT. Starmed Tunggal Indonesia`)** pada domain **`v2.medalin.co.id`** menggunakan arsitektur Duta Tunggal V2 pada branch `medalin`, dengan sumber data V1 dari dump `u690598700_starmed.sql`.

> **Checklist Keamanan Wajib Produksi:** selalu backup database sebelum migrasi, set `APP_ENV=production`, `APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`, dan `APP_TIMEZONE=Asia/Jakarta`! Jangan commit `.env` atau dump `.sql` ke Git.

## 1. Persiapan Server & Kode

- PHP **8.3+**, MySQL **8.0+** / MariaDB **10.11+** (`utf8mb4`), Node **20+**, Composer **2+**
- Document root: `/var/www/medalin-v2/public` + SSL HTTPS aktif untuk `v2.medalin.co.id`

```bash
git clone -b medalin <URL_REPO> /var/www/medalin-v2
cd /var/www/medalin-v2
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan storage:link
```

## 2. Konfigurasi `.env`

```env
APP_NAME="Starmed ERP"
APP_ENV=production
APP_DEBUG=false
DEBUGBAR_ENABLED=false
APP_TIMEZONE=Asia/Jakarta
APP_URL=https://v2.medalin.co.id

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=medalin_v2
DB_USERNAME=<user_db_aplikasi>
DB_PASSWORD=<password_db_kuat>

SESSION_SECURE_COOKIE=true
LEGACY_V1_MEDALIN_DB=starmed_v1
LEGACY_V1_DOC_PREFIX=MDL-
```

Jalankan `php artisan key:generate`.

## 3. Siapkan Database Sumber (`starmed_v1`) & Target (`medalin_v2`)

```sql
CREATE DATABASE starmed_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE medalin_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT SELECT ON starmed_v1.* TO '<user_db_aplikasi>'@'localhost';
GRANT ALL PRIVILEGES ON medalin_v2.* TO '<user_db_aplikasi>'@'localhost';
FLUSH PRIVILEGES;
```

```bash
mysql -u root -p --default-character-set=utf8mb4 starmed_v1 < /path/aman/u690598700_starmed.sql
# Verifikasi jumlah tabel = 49:
mysql -u root -p -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='starmed_v1';"
```

## 4. Migrasi Skema, Seeder Inti, Kurs & Data V1 → V2

```bash
php artisan migrate --force
php artisan db:seed --class=PermissionSeeder --force
php artisan db:seed --class=RoleSeeder --force
php artisan db:seed --class=CurrencySeeder --force
php artisan db:seed --class=ChartOfAccountSeeder --force
php artisan db:seed --class=ManufacturingCoaSeeder --force
php artisan db:seed --class=HppSeeder --force
```

**Penting — Sinkronkan kurs `currencies` sesuai `starmed_v1.stm_currencies` sebelum migrasi PO:**
- `USD`: `15600.00`, `SGD`: `10700.00`, `EUR`: `17800.00`, `JPY`: `155.00`, `CNY`: `2400.00`.

```bash
# 1) Cek awal (read-only):
php artisan legacy:migrasi-v1 --sumber=medalin

# 2) Eksekusi penuh (49/49 tabel ke transaction_archives + 36 user + dokumen MDL-*):
php artisan legacy:migrasi-v1 --sumber=medalin --execute
```

## 5. Checklist Pra-Operasional & Optimasi

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

- Uji login 1–2 akun asli staf V1 (`username`) untuk memastikan hash 53-karakter (`$2y$10$`) cocok. (`26` user aktif V1 tanpa email → gunakan **`username`**.)
- Lengkapi di aplikasi sebelum operasional: rekening **Kas & Bank**, **Pajak**, **Periode & Pengaturan Akuntansi**, **Aturan Persetujuan**, **Armada & Driver**, dan ubah email kop dokumen di `app_settings` (bukan `admdt123@gmail.com`).
- Bila ada file CSV upload lama dari `stm_stock_modification` (20 baris) di hosting V1, salin ke `storage/app/public/uploads/`.
- Setelah go-live disetujui, rotasi password DB dan hapus `starmed_v1` hanya setelah backup `medalin_v2` tersimpan aman.

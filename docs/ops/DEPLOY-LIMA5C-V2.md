# Panduan Deployment `v2.lima5c.com` (Branch `lima5c`)

Panduan ini menyiapkan aplikasi **Lima5C ERP (`PT Daya Teknik Unggul`)** di server produksi `v2.lima5c.com` menggunakan arsitektur & skema database Duta Tunggal V2 pada branch `lima5c`, dengan sumber data dari dump V1 (`u611892851_limac.sql`).

> **Prasyarat Keamanan:** Selalu buat backup database & file `.env` sebelum migrasi. Jangan pernah mem-push `.env`, file dump `.sql`, atau kredensial ke Git.

---

## 1. Persiapan Server & Kode

- PHP **8.3+** (ekstensi: `mbstring`, `pdo_mysql`, `xml`, `curl`, `zip`, `gd`/`imagick`, `bcmath`, `intl`)
- MySQL **8.0+** / MariaDB **10.11+** (`utf8mb4`)
- Node.js **20+** & Composer **2+**
- Web server (Nginx / Apache) dengan document root mengarah ke `/var/www/lima5c-v2/public` dan SSL HTTPS aktif untuk `v2.lima5c.com`

```bash
git clone -b lima5c <URL_REPO> /var/www/lima5c-v2
cd /var/www/lima5c-v2
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan storage:link
```

## 2. Konfigurasi `.env`

Salin `.env.example` ke `.env`, lalu sesuaikan:

```env
APP_NAME="Lima5C ERP"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://v2.lima5c.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lima5c_v2
DB_USERNAME=<user_db_aplikasi>
DB_PASSWORD=<password_db_kuat>

SESSION_SECURE_COOKIE=true
LEGACY_V1_LIMAC_DB=limac_v1
LEGACY_V1_DOC_PREFIX=LMC-
```

Jalankan:
```bash
php artisan key:generate
```

## 3. Siapkan Database Sumber (`limac_v1`) & Target (`lima5c_v2`)

Sebagai root MySQL di server:

```sql
CREATE DATABASE limac_v1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE lima5c_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT SELECT ON limac_v1.* TO '<user_db_aplikasi>'@'localhost';
GRANT ALL PRIVILEGES ON lima5c_v2.* TO '<user_db_aplikasi>'@'localhost';
FLUSH PRIVILEGES;
```

Muat dump V1 ke database sementara `limac_v1`:
```bash
mysql -u root -p --default-character-set=utf8mb4 limac_v1 < /path/aman/u611892851_limac.sql
```

Pastikan jumlah tabel = **50**:
```bash
mysql -u root -p -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='limac_v1';"
```

## 4. Migrasi Skema & Data V1 → V2

```bash
php artisan migrate --force
php artisan db:seed --class=RoleSeeder --force
php artisan db:seed --class=PermissionSeeder --force
php artisan db:seed --class=ChartOfAccountSeeder --force

# Pastikan mata uang SGD & CNY ada di master currencies (dipakai PO V1 limac!)
# Contoh via tinker/SQL: SGD (10700.00), CNY (2600.00) sesuai dtm_currencies.

# 1) Cek awal (read-only, tanpa menulis data):
php artisan legacy:migrasi-v1 --sumber=limac

# 2) Eksekusi penuh (termasuk 50/50 tabel ke transaction_archives & 119 user):
php artisan legacy:migrasi-v1 --sumber=limac --execute
```

Pastikan output rekonsiliasi:
- **Arsip lengkap 50/50 tabel**, **Stok semua gudang**, **Quotation**, **SO**, **Invoice Penjualan**, **PO (6.251)**, **Invoice Pembelian (6.247)**, **Mutasi Stok**, **Penyesuaian Stok**, **User (119)** = **`COCOK`**.
- **Catatan Order Request (OR):** `1.476` dari `6.430` OR historis memiliki `product_code` yang sudah tidak ada di `dtm_products` sehingga tidak dibuatkan baris aktif di `order_requests` (yang dibuat aktif: `4.954`), namun **seluruh `6.430` baris `requests` dan seluruh `requests_detail` tetap tersimpan utuh di `transaction_archives`**.
Laporan tersimpan di `storage/app/migrasi-v1/`.

## 5. Verifikasi Akun Login & Lampiran/Foto

- **Login User V1:** 119 akun (`97 Aktif`, `22 Tidak Aktif`) dimigrasi ke tabel `users` beserta mapping peran dari `dtm_levels`.
  - **94 user aktif tidak memiliki email di V1** (diberi email sintetik `<username>@lima5c.local`); semua user bisa login memakai **`username`**.
  - **Wajib uji manual 1–2 akun nyata** setelah deploy untuk memastikan hash password 53-karakter V1 cocok dengan prefiks `$2y$10$`. Jika ada user yang gagal login, reset password lewat menu Pengaturan → Pengguna (oleh Owner/Super Admin).
- **Foto & Lampiran:**
  - Pada dump SQL `u611892851_limac.sql`, tabel `dtm_sales_photo`, `dtm_purchases_photo`, dan `dtm_mutations_photo` berisi **0 baris**.
  - Tabel `dtm_stock_modification` menyimpan **19 nama file CSV** (upload stok lama). Jika file CSV/lampiran lama tersedia di hosting V1 (`public_html/uploads/`), salin ke `storage/app/public/uploads/` dan pastikan `public/storage` aktif (`php artisan storage:link`).

## 6. Optimasi & Smoke Test Produksi

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Checklist smoke test read-only:
- `https://v2.lima5c.com/login` tampil tema **Slate Abu-Abu** dengan branding **Lima5C / PT Daya Teknik Unggul** tanpa error console.
- Login akun Owner/Super Admin berhasil, menu sidebar & topbar tampil normal.
- Jumlah data Master, Stok, SO, PO, Invoice (`LMC-*`), Piutang, Hutang, dan `transaction_archives` cocok dengan laporan migrasi.
- Setujui cut-off V1 → V2, lalu hapus database sementara `limac_v1` hanya setelah laporan disetujui dan backup `lima5c_v2` tersimpan aman.

## 7. Rollback

```bash
# Kembalikan lima5c_v2 dari backup sebelum migrasi
mysql -u root -p lima5c_v2 < /path/aman/backup-lima5c-v2.sql
# Atau hapus database baru bila belum dipakai operasional
# DROP DATABASE lima5c_v2;
```

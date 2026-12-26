# Panduan Deploy Produksi: Toko178 ERP (`v2.toko178.com`)

**Branch Git:** `toko178`  
**Database Produksi:** `u685360253_toko178_v2` @ `153.92.15.21:3306` (`12.3.4-MariaDB-log`, `utf8mb4`)  
**Ukuran DB Lokal Terverifikasi:** **`858,8 MB`** (`157` tabel, `transaction_archives`: `605.491` baris)

> [!CAUTION]
> **Jangan pernah** mencatat password database atau password user di repository, log, atau screenshot.

## 1. Konfigurasi Server Aplikasi (`v2.toko178.com`)
1. Clone / pull branch **`toko178`** ke document root `v2.toko178.com` (arahkan web root ke `/public`).
2. Pastikan `.env` produksi berisi (isi rahasia langsung di server):
   ```env
   APP_NAME="Toko178 ERP"
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://v2.toko178.com
   ASSET_URL=https://v2.toko178.com
   APP_TIMEZONE=Asia/Jakarta
   LEGACY_V1_DOC_PREFIX=T178-

   DB_CONNECTION=mysql
   DB_HOST=153.92.15.21
   DB_PORT=3306
   DB_DATABASE=u685360253_toko178_v2
   DB_USERNAME=u685360253_toko178_v2
   DB_PASSWORD=<ISI_DI_SERVER>
   ```
3. Jalankan perintah pasca-deploy:
   ```bash
   composer install --no-dev --optimize-autoloader
   php artisan config:clear
   php artisan cache:clear
   php artisan view:clear
   php artisan route:clear
   php artisan storage:link
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
   *(Folder `public/build/` sudah ter-track di Git, tidak perlu `npm run build` di server.)*

## 2. Tindak Lanjut Akun & Data Operasional
- Konfirmasi pembuatan akun `ralamzah@gmail.com`, `superadmin` (gunakan password kuat), dan 10 role kosong (`Admin Pengiriman`, `Auditor`, `Checker`, `Customer Service`, `Delivery Driver`, `IT Support`, `Kasir`, `Purchasing`, `Purchasing Manager`, `Warehouse Staff`).
- Tim finance melengkapi nomor rekening asli pada `cash_bank_accounts` dan memverifikasi email perusahaan di `app_settings.company_email` serta kurs valuta asing (`dtm_currencies` saat ini: `USD 14.300`, `SGD 10.700`, `EUR 17.800`, `JPY 155`, `CNY 2.400`).
- Verifikasi pasca-deploy read-only: `/login` memuat `TOKO178 [ERP]` warna `#0369a1` + toggle password, dan seluruh rute utama mengembalikan HTTP `200` tanpa error/debugbar/`LEGACY-`.

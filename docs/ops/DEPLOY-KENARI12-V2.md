# Panduan Deploy Produksi: Kenari ERP (`v2.kenari12.com`)

**Branch Git:** `kenari12`  
**Database Produksi:** `n1605981_kenari12_v2` di `194.163.41.117:3306` (`10.11.20-MariaDB-cll-lve`, terverifikasi kosong `0` tabel)  
**Ukuran DB Lokal Terverifikasi:** **`6.437,5 MB` (`6,29 GB`)** across `157` tabel (`transaction_archives`: `5.932.881` baris)

> [!CAUTION]
> **Jangan pernah** mencatat password database atau password user di repository, log, atau screenshot. Pastikan hosting memiliki **ruang disk kosong minimal `12–15 GB`** sebelum melakukan restore `n1605981_kenari12_v2`.

## 1. Persiapan Lokal & Transfer Database
1. Pastikan branch `kenari12` sudah di-commit & di-push ke `origin/kenari12`.
2. Export `kenari12_v2` terkompresi gzip dari MySQL lokal (tanpa menulis password di command line):
   ```powershell
   & "C:\laragon\bin\mysql\mysql-8.0.30-winx64\bin\mysqldump.exe" -u root `
     --single-transaction --quick --default-character-set=utf8mb4 `
     kenari12_v2 --result-file="kenari12_v2.sql"
   # Kompres ke .gz lalu unggah via SCP/SFTP ke server (bukan phpMyAdmin)
   ```
3. Restore di server melalui SSH (menggunakan variabel `MYSQL_PWD` atau file `~/.my.cnf` berizin `600`):
   ```bash
   gunzip -c kenari12_v2.sql.gz | mysql -h 194.163.41.117 -P 3306 -u n1605981_kenari12_v2 \
     --default-character-set=utf8mb4 n1605981_kenari12_v2
   ```
4. Verifikasi cepat pasca-restore (read-only):
   - Total tabel = `157`
   - `transaction_archives` = `5.932.881` baris
   - `sale_orders` = `176.298`, invoice penjualan = `176.233` (`11.108` cabang + `165.125` pusat)
   - `products` = `10.914`, `cabangs` = `6`, `warehouses` = `41`, `users` = `241`

## 2. Konfigurasi Server Aplikasi (`v2.kenari12.com`)
1. Clone / pull branch **`kenari12`** ke document root `v2.kenari12.com` (arahkan web root ke `/public`).
2. Pastikan `.env` produksi berisi (sesuaikan rahasia di server saja):
   ```env
   APP_NAME="Kenari ERP"
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://v2.kenari12.com
   ASSET_URL=https://v2.kenari12.com
   APP_TIMEZONE=Asia/Jakarta
   LEGACY_V1_DOC_PREFIX=KNR-

   DB_CONNECTION=mysql
   DB_HOST=194.163.41.117
   DB_PORT=3306
   DB_DATABASE=n1605981_kenari12_v2
   DB_USERNAME=n1605981_kenari12_v2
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
4. Verifikasi konfigurasi operasional sudah masuk (idempoten):
   ```bash
   php artisan db:seed --class="Database\\Seeders\\KenariOpsConfigSeeder" --force
   ```

## 3. Tindak Lanjut Akun & Data Operasional (Setelah Konfirmasi Pemilik)
- Buat akun **Super Admin pribadi** (`ralamzah@gmail.com`) + akun **Super Admin operasional terpisah** (mis. `superadmin_knr`) sesuai pola 3 tenant sebelumnya.
- Lengkapi akun untuk **8 role yang masih kosong**: `Admin Pengiriman`, `Auditor`, `Checker`, `Customer Service`, `Delivery Driver`, `IT Support`, `Purchasing`, `Purchasing Manager`.
- Tim finance memverifikasi **kurs valuta asing** (`currencies`: saat ini memakai kurs pusat `knr_currencies`, berbeda dari `dtm_currencies`).
- Tim finance melengkapi **nomor rekening asli** pada `cash_bank_accounts` dan email resmi perusahaan pada `app_settings.company_email`.
- Jika file fisik 2 foto mutasi tahun 2021 (`knr_mutations_photo`) ditemukan di backup lama, unggah ke `storage/app/public/`.

## 4. Verifikasi Pasca-Deploy (Read-Only)
- Pastikan `https://v2.kenari12.com/login` memuat `KENARI [ERP]`, tombol `#be123c`, dan ikon show/hide password.
- Uji login akun Super Admin operasional dan pastikan navigasi utama (`/dashboard`, `/penjualan/so`, `/penjualan/invoice`, `/pembelian/po`, `/gudang/stok`, `/gudang/transfer`, `/gudang/penyesuaian`, `/master/produk`, `/master/cabang`, `/pengaturan/pengguna`) HTTP `200`, `0` error konsol, `0` debugbar, `0` prefiks `LEGACY-`.
- Rekonsiliasi read-only langsung antara DB produksi `n1605981_kenari12_v2` dan `kenari12_v1_pusat` / `kenari12_v1_cab`.

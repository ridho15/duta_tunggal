# Security Baseline — WAF, Zero Trust, Secret, Anti Malware, Security Test

Status per 29 Nov 2026. "Sudah di kode" = ikut terpasang saat deploy dan tidak mengubah perilaku aplikasi.
"Perlu tindakan server" = dikerjakan pemegang server, terjadwal, di luar jam kerja.

## 1. Sudah di kode

| Kontrol | Lokasi | Catatan |
|---|---|---|
| Header keamanan (anti clickjacking, MIME sniffing, referrer, permissions) | `app/Http/Middleware/SecurityHeaders.php` | `SECURITY_HEADERS=false` untuk mematikan; HSTS hanya bila `SECURITY_HSTS=true` |
| Rate limit login & endpoint health | `routes/web.php`, `routes/api.php` | login 10/menit, health 30/menit |
| Hak akses per halaman/aksi (least privilege) | checklist Peran & Hak Akses | setiap route dicek `EnforceAccess` |
| Audit keamanan server | `php artisan ops:security-check` | APP_DEBUG, APP_KEY, password DB bawaan, cookie Secure, izin `.env`, web shell di folder unggahan, ClamAV opsional, kesehatan. Exit 1 bila ada FAIL |
| Security test di CI | `.github/workflows/security.yml` | composer audit, npm audit (produksi), gitleaks (secret bocor), pola fungsi berbahaya, APP_DEBUG produksi; tiap push + mingguan |
| Dependensi diperbarui | `composer.lock`, `package-lock.json` | celah produksi composer & npm ditutup (sisa hanya alat dev: phpunit, psysh) |

## 2. Temuan yang perlu tindakan server (prioritas)

1. **APP_DEBUG / APP_ENV** — `docker-compose.override.yml` men-set `APP_ENV=local`, `APP_DEBUG=true`. Bila file ini ikut terpakai di server publik,
   halaman error membuka detail kode/konfigurasi. Solusi: di server jangan pakai override (`docker compose -f docker-compose.duta-tunggal.yml up -d`)
   atau set `APP_ENV=production`, `APP_DEBUG=false`, lalu `php artisan config:cache`. Cek: `php artisan ops:security-check`.
2. **Port MySQL terbuka** — `13307:3306` terbuka ke semua interface. Solusi: ubah menjadi `127.0.0.1:13307:3306` (akses lokal / SSH tunnel saja),
   dan/atau firewall `ufw deny 13307`. Aplikasi tidak terpengaruh (terhubung lewat jaringan Docker internal).
3. **Password bawaan** — fallback `secret` / `change-me-root` di docker-compose. Pastikan `.env.docker` server berisi password acak ≥ 16 karakter;
   ganti juga di MySQL (`ALTER USER`). Rotasi bila pernah dibagikan lewat chat/email.
4. **`.env` izin** — `chmod 640 .env*` dan pemilik user deploy.

## 3. WAF

Rekomendasi: **Cloudflare** (paket Free/Pro) di depan domain.
- DNS proxied (awan oranye), SSL "Full (strict)", "Always Use HTTPS".
- Managed Rules (OWASP) + Bot Fight Mode; rate limit `/login` (mis. 20/menit/IP).
- Batasi akses origin: firewall server hanya menerima port 80/443 dari IP Cloudflare.
- Laravel sudah membaca IP asli lewat `TRUSTED_PROXIES`.
Setelah HTTPS penuh dan stabil 1–2 minggu: `SECURITY_HSTS=true`, `SESSION_SECURE_COOKIE=true`.

## 4. Zero Trust

Prinsip: tidak ada akses yang dipercaya hanya karena "dari dalam jaringan".
- **Admin server**: SSH hanya dengan kunci (password login dimatikan), lewat Cloudflare Tunnel / Tailscale / VPN; port 22 tidak terbuka publik.
- **Database**: tidak ada port publik (lihat temuan 2); akses manual lewat SSH tunnel.
- **Aplikasi**: setiap request dicek login + checklist hak akses (sudah); 2FA untuk Owner / Super Admin / Finance (tahap berikutnya,
  bisa memakai Cloudflare Access di depan halaman admin tanpa mengubah kode).
- **Akun**: satu orang satu akun, nonaktifkan akun karyawan keluar di hari yang sama.

## 5. Secret Management

- Secret hanya di `.env` server (tidak di git; gitleaks di CI memblokir yang bocor). File contoh tidak lagi berisi APP_KEY / password.
- Simpan salinan `.env` produksi di password manager (Bitwarden/1Password) milik Owner, bukan di chat.
- Rotasi: password DB & akun admin tiap 6 bulan atau saat orang berakses keluar; `APP_KEY` **jangan** dirotasi tanpa rencana (data terenkripsi & sesi).
- Backup tidak menyimpan password (diambil dari container saat jalan).

## 6. Anti Malware

- `ops:security-check` memindai `storage/app/public` & `public` untuk skrip/web shell (file .php/.phtml/... atau gambar/PDF berisi kode PHP).
  Jadwalkan harian: `0 6 * * * cd /var/www/duta_tunggal && php artisan ops:security-check --no-health || <kirim alarm>`.
- ClamAV: `apt install clamav && freshclam`, lalu `OPS_CLAMAV=true` (pemindaian ikut perintah di atas).
- Unggahan aplikasi sudah dibatasi tipe & ukuran (mis. lampiran PDF/JPG/PNG ≤ 5 MB) dan disimpan dengan nama acak.

## 7. Security Test

| Jenis | Cara | Frekuensi |
|---|---|---|
| Dependency & secret scan | `security.yml` (otomatis) | tiap push + mingguan |
| Konfigurasi server | `php artisan ops:security-check` | harian (cron) |
| Uji akses per peran | test suite (`tests/`) | tiap push |
| Scan web luar (DAST) | OWASP ZAP baseline ke staging: `docker run -t ghcr.io/zaproxy/zaproxy:stable zap-baseline.py -t https://<staging>` | bulanan, **jangan** ke produksi jam kerja |
| Pentest pihak ketiga | vendor independen | tahunan / sebelum go-live besar |

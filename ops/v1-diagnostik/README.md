# Diagnostik baca-saja di server V1 (2belas.com)

Satu file PHP agar sesi Claude bisa membaca database V1 lewat HTTPS sebagai pembanding V2, tanpa membuka port MySQL.

## Pasang (sekali, lewat cPanel File Manager atau FTP)
1. Upload `diag-sql.php` ke `public_html` (boleh diganti nama yang sulit ditebak).
2. Salin `diag-sql.config.example.php` menjadi `diag-sql.config.php` **satu folder di atas** `public_html`, lalu isi:
   token acak min. 32 karakter, `dsn` (host & nama database V1), username & password MySQL. Sebaiknya user MySQL khusus
   yang hanya punya hak SELECT.
3. Bila hosting Apache membuang header Authorization (balasan 401 walau token benar), tambahkan ke `public_html/.htaccess`:
   ```
   RewriteEngine On
   RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
   ```
4. Simpan token yang sama di pengaturan environment sesi Claude (Network secrets, host 2belas.com, header Authorization, Bearer).
5. Bila hosting memasang halaman anti-bot, kecualikan path file ini.

## Pengaman
Token (hash_equals), satu perintah per permintaan, hanya SELECT/WITH/SHOW/DESCRIBE/EXPLAIN, sesi MySQL `READ ONLY`
(MySQL menolak semua penulisan), maks 1000 baris & 20 detik, kolom password/token/secret ditolak dan disamarkan,
setiap query dicatat di `diag-sql.log` di luar `public_html`.

## Tutup akses
Hapus `diag-sql.php`, atau kosongkan `token` di config.

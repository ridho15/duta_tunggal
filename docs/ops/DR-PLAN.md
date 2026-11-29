# DR Plan — Backup, PITR, LTR & Latihan Pemulihan

Dokumen ini menjelaskan cara data ERP dicadangkan dan dipulihkan. Semua skrip ada di `ops/backup/` dan **hanya membaca**
database produksi; pemulihan selalu ke database **baru** sehingga produksi tidak pernah tertimpa otomatis.

## 1. Target

| Ukuran | Target | Dasar |
|---|---|---|
| **RPO** (data maksimal yang boleh hilang) | ≤ 1 jam; ≤ beberapa detik bila binlog server masih utuh | binlog disalin tiap jam; saat server masih hidup binlog terakhir bisa dibaca langsung |
| **RTO** (lama sistem pulih) | ≤ 4 jam | durasi restore aktual dicatat tiap latihan (`dr-exercise-*.txt`) |
| **LTR** (simpan jangka panjang) | harian 14, mingguan 8, bulanan 24, tahunan 10 | `KEEP_*` di `backup.env` |

## 2. Komponen

| Skrip | Jadwal | Isi |
|---|---|---|
| `backup.sh` | harian 01:17 | dump konsisten (`--single-transaction`, posisi binlog dicatat) + salin binlog + arsip `storage/app` (lampiran, tanda tangan) + `SHA256SUMS` + `info.json`; rotasi GFS; salinan offsite (rclone) bila diisi; tulis `LAST_SUCCESS` |
| `binlog-sync.sh` | tiap jam :41 | salin binlog yang sudah ditutup (deteksi reset penomoran: arsip lama dipindah, bukan ditimpa) |
| `restore-pitr.sh "YYYY-MM-DD HH:MM:SS" [db_baru]` | manual | dump terakhir sebelum waktu itu + putar ulang binlog sampai waktu itu → database `<db>_pulih_YYYYmmdd_HHMM` |
| `verify-restore.sh` | tiap tanggal 1, 03:23 | **DR exercise** otomatis: pulihkan backup terakhir ke `dr_latihan_*`, cocokkan jumlah tabel/baris & keseimbangan jurnal, catat RTO, hapus database latihan, tulis `LAST_DR_TEST` |

Folder hasil: `BACKUP_ROOT/{daily,weekly,monthly,yearly}/<tanggal-jam>/` dan `BACKUP_ROOT/binlog/`.

## 3. Pemasangan (sekali, oleh pemegang server)

1. Pastikan binlog MySQL aktif (MySQL 8 aktif secara bawaan): `SHOW VARIABLES LIKE 'log_bin';` → `ON`.
   Sarankan `binlog_expire_logs_seconds` ≥ 3 hari agar binlog tidak dihapus server sebelum tersalin.
2. `cp ops/backup/backup.env.example ops/backup/backup.env` lalu sesuaikan `BACKUP_ROOT` (disk berbeda dari data MySQL bila ada).
   Password tidak ditulis di file ini; diambil dari container MySQL (mode Docker) atau `MYSQL_DEFAULTS_FILE` (chmod 600).
3. Jalankan sekali manual: `ops/backup/backup.sh` → cek `BACKUP_ROOT/daily/...` dan `LAST_SUCCESS`.
4. Jalankan `ops/backup/verify-restore.sh` → baca `BACKUP_ROOT/dr-exercise-<tanggal>.txt`.
5. Pasang cron dari `ops/backup/crontab.example`.
6. **Offsite (wajib untuk DR sungguhan):** `rclone config` (Google Drive / S3 / Backblaze / server lain), isi `RCLONE_REMOTE=nama:folder`.
   Tanpa offsite, kerusakan disk / server hilang = backup ikut hilang.
7. Isi `ALERT_WEBHOOK` (mis. webhook Telegram/Slack) agar kegagalan backup langsung terkirim.
8. Opsional — monitor: isi `BACKUP_STATUS_FILE=BACKUP_ROOT/LAST_SUCCESS` dan `DR_TEST_STATUS_FILE=BACKUP_ROOT/LAST_DR_TEST` di `.env`
   aplikasi (Docker: mount folder backup read-only ke container app). Lihat `OBSERVABILITY.md`.

## 4. Skenario & langkah pemulihan

### A. Salah input / data terhapus (server sehat)
1. Tentukan waktu **sebelum** kejadian (lihat log aktivitas / jurnal).
2. `ops/backup/restore-pitr.sh "2026-11-28 14:05:00"` → database `..._pulih_20261128_1405`.
3. Ambil data yang dibutuhkan dari database pulihan (ekspor tabel/baris tertentu) dan masukkan kembali ke produksi melalui aplikasi
   atau skrip yang diperiksa dua orang. Produksi **tidak** diganti seluruhnya untuk kasus ini.
4. Setelah selesai dan disetujui, database pulihan boleh dihapus manual.

### B. Database rusak / server mati (perlu ganti database)
1. Umumkan sistem sedang pemeliharaan; hentikan app (`docker compose stop app`) agar tidak ada transaksi baru.
2. Salin binlog terakhir dari server bila masih bisa dibaca (`binlog-sync.sh`) → RPO hanya beberapa detik.
3. `restore-pitr.sh "<waktu terakhir yang benar>"`.
4. Periksa: jumlah transaksi hari itu, saldo kas/bank, neraca saldo seimbang.
5. Arahkan aplikasi ke database pulihan (`DB_DATABASE` di `.env` → `php artisan config:cache`) atau rename database. Disetujui Owner.
6. Pulihkan berkas `storage/app` dari `storage.tar.gz` pada folder backup yang sama.
7. Jalankan app, uji login + 1 transaksi, umumkan selesai. Catat RTO aktual.

### C. Server hilang total
Siapkan server baru (Docker + repo, lihat `docs/production-deployment.md`), ambil backup dari offsite (`rclone copy`), lalu langkah B.3–B.7.

## 5. Latihan pemulihan (DR exercise)

- Otomatis bulanan (`verify-restore.sh`): membuktikan backup bisa dipulihkan, bukan sekadar ada.
- Manual tiap 3 bulan: jalankan skenario A dengan waktu acak dan skenario B di server cadangan / laptop; catat waktu tiap langkah.
- Hasil latihan disimpan bersama backup (`dr-exercise-*.txt`). Gagal = tindak lanjut dalam 1 minggu.

## 6. Peran

| Peran | Tugas |
|---|---|
| Owner | menyetujui penggantian database produksi, menerima laporan latihan |
| Developer / pemegang server | pasang cron & offsite, menjalankan pemulihan, memperbaiki bila alarm |
| Finance Manager | memverifikasi angka (kas, piutang, neraca) setelah pemulihan |

## 7. Catatan teknis

- Dump memakai `--source-data=2` (MySQL ≥ 8.0.26) / `--master-data=2` sehingga posisi binlog dump tercatat; PITR memutar binlog mulai posisi itu.
- Bila penomoran binlog di-reset (`RESET MASTER`, volume diganti), binlog lama dipindah ke `binlog-arsip-*` dan backup penuh berikutnya menjadi titik awal baru.
- Binlog lebih tua dari dump tertua yang masih disimpan dibersihkan otomatis.
- Skrip diuji 29 Nov 2026 di MariaDB/MySQL lokal: baris sebelum batas waktu kembali; insert salah dan delete setelah batas tidak ikut.

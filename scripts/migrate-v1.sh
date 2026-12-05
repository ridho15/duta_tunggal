#!/usr/bin/env bash
# Migrasi V1 dutatunggal.com (database inventory + inventorycab) ke V2. Protokol lengkap: docs/ops/MIGRASI-V1.md
#
# Pakai (di dalam container app, dari folder aplikasi):
#   bash scripts/migrate-v1.sh /lokasi/folder-dump
# Folder dump berisi PERSIS: n1605981_inventory.sql dan n1605981_inventorycab.sql (boleh .sql.gz).
# Database lain (nepelindo, starmed, smd, dtk, ecommerce, panel_duta_tunggal) TIDAK dimigrasi dan ditolak.
#
# Urutan: cek file → backup database V2 → muat dump ke database `inventory` & `inventory_cab` → cek (tanpa menulis)
#         → konfirmasi "MIGRASI" → eksekusi → pencocokan V1 vs V2. Butuh MYSQL_ROOT_PASSWORD (membuat database & hak baca).
set -euo pipefail
cd "$(dirname "$0")/.."

DUMP_DIR="${1:-}"
fail() { echo; echo "GAGAL: $1"; echo "Solusi: $2"; exit 1; }

[ -n "$DUMP_DIR" ] || fail "folder dump belum diisi." "bash scripts/migrate-v1.sh /lokasi/folder-dump"
[ -d "$DUMP_DIR" ] || fail "folder $DUMP_DIR tidak ada." "Salin kedua file dump ke folder itu (di dalam container)."
command -v mysql >/dev/null || fail "perintah mysql tidak ada." "Jalankan script ini di dalam container app (docker exec -it duta-tunggal-app-php83 bash)."
command -v mysqldump >/dev/null || fail "perintah mysqldump tidak ada." "Jalankan di dalam container app."

find_dump() {  # $1 = nama dasar
    for ext in sql sql.gz; do [ -f "$DUMP_DIR/$1.$ext" ] && { echo "$DUMP_DIR/$1.$ext"; return; }; done
}
PUSAT=$(find_dump n1605981_inventory || true)
CABANG=$(find_dump n1605981_inventorycab || true)
[ -n "$PUSAT" ] || fail "n1605981_inventory.sql tidak ada di $DUMP_DIR." "Ambil dari folder Drive Database, salin ke $DUMP_DIR."
[ -n "$CABANG" ] || fail "n1605981_inventorycab.sql tidak ada di $DUMP_DIR." "Ambil dari folder Drive Database, salin ke $DUMP_DIR."
OTHER=$(ls "$DUMP_DIR" | grep -E '\.sql(\.gz)?$' | grep -vE '^n1605981_(inventory|inventorycab)\.sql(\.gz)?$' || true)
[ -z "$OTHER" ] || fail "ada dump lain di $DUMP_DIR: $OTHER" "Hanya dutatunggal.com yang dimigrasi. Pindahkan file lain keluar dari folder ini."

# Kredensial database V2 dari konfigurasi Laravel (tidak ditampilkan)
cfg() { php -r 'require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config($argv[1]);' "$1"; }
DB_HOST=$(cfg database.connections.mysql.host); DB_PORT=$(cfg database.connections.mysql.port)
DB_NAME=$(cfg database.connections.mysql.database); DB_USER=$(cfg database.connections.mysql.username)
export MYSQL_PWD; MYSQL_PWD=$(cfg database.connections.mysql.password)
[ -n "${MYSQL_ROOT_PASSWORD:-}" ] || fail "MYSQL_ROOT_PASSWORD belum diisi." "export MYSQL_ROOT_PASSWORD=... (password root MySQL server V2) lalu jalankan lagi."
root() { MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h "$DB_HOST" -P "$DB_PORT" -uroot "$@"; }
root -e 'SELECT 1' >/dev/null 2>&1 || fail "tidak bisa masuk MySQL sebagai root." "Periksa MYSQL_ROOT_PASSWORD."

OUT=storage/app/migrasi-v1; mkdir -p "$OUT"; TS=$(date +%Y%m%d-%H%M%S)

case "$DB_NAME" in inventory|inventory_cab) fail "database V2 bernama $DB_NAME, sama dengan nama database sementara V1." "Ganti nama database sementara di script ini atau pakai database V2 lain.";; esac

echo "== 1. Backup database V2 ($DB_NAME)"
BACKUP="$OUT/backup-v2-$TS.sql.gz"
mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" --single-transaction --routines --no-tablespaces "$DB_NAME" 2>"$OUT/backup-v2-$TS.err" | gzip > "$BACKUP" \
    || fail "backup V2 gagal: $(head -c 300 "$OUT/backup-v2-$TS.err")" "Periksa ruang disk dan hak user database, lalu jalankan lagi. Migrasi belum dimulai."
[ "$(gzip -dc "$BACKUP" | tail -c 200 | grep -c 'Dump completed')" = 1 ] \
    || fail "backup V2 tidak lengkap." "Periksa ruang disk dan hak user database, lalu jalankan lagi. Migrasi belum dimulai."
rm -f "$OUT/backup-v2-$TS.err"
echo "   OK: $BACKUP"

dump_cat() { if [[ "$1" == *.gz ]]; then gzip -dc "$1"; else cat "$1"; fi; }
load() {  # $1 = nama database sementara, $2 = file dump, $3 = prefix tabel V1 (knr / dtm)
    dump_cat "$2" | tail -c 2000 | grep -qE '^COMMIT;|Dump completed' \
        || fail "file $2 tidak lengkap (akhir file tidak ditemukan)." "Unduh ulang dump dari server V1 lalu jalankan lagi."
    if dump_cat "$2" | grep -qiE '^(USE |CREATE DATABASE)'; then
        fail "file $2 berisi perintah USE/CREATE DATABASE." "Ekspor ulang dari phpMyAdmin tanpa opsi buat database, agar dump hanya masuk ke database $1."
    fi
    local expected; expected=$(dump_cat "$2" | grep -c '^CREATE TABLE')
    local existing; existing=$(root -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1'")
    if [ "$existing" != "0" ]; then
        local own; own=$(root -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1' AND TABLE_NAME='$3_products'")
        [ "$own" = "1" ] || fail "database $1 sudah ada di server tetapi bukan salinan V1 (tidak ada tabel $3_products)." "Database itu milik aplikasi lain: jangan dihapus. Hubungi Ko Handy sebelum lanjut."
        echo "   Database $1 berisi salinan V1 lama: dimuat ulang dari $2 agar sama persis dengan dump terbaru."
    fi
    root -e "DROP DATABASE IF EXISTS \`$1\`; CREATE DATABASE \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" \
        || fail "tidak bisa membuat database $1." "Periksa hak root MySQL."
    echo "   Memuat $2 ke $1 (bisa lama untuk file besar)..."
    dump_cat "$2" | root "$1" || fail "gagal memuat $2 ke $1 (lihat pesan MySQL di atas)." "Perbaiki file dump lalu jalankan lagi. Data V2 belum diubah."
    local loaded; loaded=$(root -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1'")
    [ "$loaded" = "$expected" ] || fail "database $1 berisi $loaded tabel, dump berisi $expected." "Muat ulang: jalankan script ini lagi."
    echo "   OK: $loaded tabel"
}
echo "== 2. Muat dump V1"
load inventory "$PUSAT" knr
load inventory_cab "$CABANG" dtm
APP_HOSTS=$(root -N -e "SELECT host FROM mysql.user WHERE user='$DB_USER'")
[ -n "$APP_HOSTS" ] || fail "user database aplikasi $DB_USER tidak ditemukan di MySQL." "Periksa DB_USERNAME di .env."
for h in $APP_HOSTS; do
    root -e "GRANT SELECT ON \`inventory\`.* TO '$DB_USER'@'$h'; GRANT SELECT ON \`inventory_cab\`.* TO '$DB_USER'@'$h';" \
        || fail "GRANT SELECT untuk $DB_USER@$h gagal (lihat pesan MySQL di atas)." "Jalankan GRANT itu manual sebagai root lalu jalankan script lagi."
done

echo "== 3. Pengecekan (tidak menulis data)"
php artisan legacy:migrasi-v1 || fail "pengecekan menemukan masalah (lihat [GAGAL] di atas)." "Perbaiki lalu jalankan script ini lagi (dump dimuat ulang otomatis)."

echo
echo "Baca hasil pengecekan di atas (target cabang/gudang, jumlah data, peringatan AWAS)."
read -r -p "Ketik MIGRASI untuk menjalankan migrasi, atau Enter untuk batal: " jawab || jawab=""
[ "$jawab" = "MIGRASI" ] || { echo "Dibatalkan. Tidak ada data V2 yang diubah."; exit 0; }

echo "== 4. Migrasi"
if php artisan legacy:migrasi-v1 --execute; then
    echo; echo "SELESAI: semua pencocokan COCOK. Laporan ada di $OUT/."
else
    echo; echo "Migrasi selesai dengan SELISIH atau berhenti di satu langkah. Laporan ada di $OUT/."
    echo "Kembalikan V2 ke kondisi sebelum migrasi bila perlu: gzip -dc $BACKUP | mysql -h $DB_HOST -P $DB_PORT -u root -p $DB_NAME"
    exit 1
fi

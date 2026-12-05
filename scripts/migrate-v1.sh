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

echo "== 1. Backup database V2 ($DB_NAME)"
mysqldump -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" --single-transaction --routines --no-tablespaces "$DB_NAME" | gzip > "$OUT/backup-v2-$TS.sql.gz"
[ "$(gzip -dc "$OUT/backup-v2-$TS.sql.gz" | tail -c 200 | grep -c 'Dump completed')" = 1 ] \
    || fail "backup V2 tidak lengkap." "Periksa ruang disk dan hak user database, lalu jalankan lagi. Migrasi belum dimulai."
echo "   OK: $OUT/backup-v2-$TS.sql.gz"

load() {  # $1 = nama database, $2 = file dump
    local tables; tables=$(root -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1'")
    if [ "$tables" != "0" ]; then
        echo "   Database $1 sudah berisi $tables tabel: dipakai apa adanya (hapus manual database $1 bila ingin memuat ulang)."
        return
    fi
    root -e "CREATE DATABASE IF NOT EXISTS \`$1\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    echo "   Memuat $2 ke $1 (bisa lama untuk file besar)..."
    if [[ "$2" == *.gz ]]; then gzip -dc "$2" | root "$1"; else root "$1" < "$2"; fi
}
echo "== 2. Muat dump V1"
load inventory "$PUSAT"
load inventory_cab "$CABANG"
root -e "GRANT SELECT ON \`inventory\`.* TO '$DB_USER'@'%'; GRANT SELECT ON \`inventory_cab\`.* TO '$DB_USER'@'%';" 2>/dev/null \
    || root -e "GRANT SELECT ON \`inventory\`.* TO '$DB_USER'@'localhost'; GRANT SELECT ON \`inventory_cab\`.* TO '$DB_USER'@'localhost';"

echo "== 3. Pengecekan (tidak menulis data)"
php artisan legacy:migrasi-v1 || fail "pengecekan menemukan masalah (lihat [GAGAL] di atas)." "Perbaiki lalu jalankan script ini lagi (dump tidak dimuat ulang)."

echo
echo "Baca hasil pengecekan di atas (target cabang/gudang, jumlah data, peringatan AWAS)."
read -r -p "Ketik MIGRASI untuk menjalankan migrasi, atau Enter untuk batal: " jawab
[ "$jawab" = "MIGRASI" ] || { echo "Dibatalkan. Tidak ada data V2 yang diubah."; exit 0; }

echo "== 4. Migrasi"
if php artisan legacy:migrasi-v1 --execute; then
    echo; echo "SELESAI: semua pencocokan COCOK. Laporan ada di $OUT/."
else
    echo; echo "Migrasi selesai dengan SELISIH atau berhenti di satu langkah. Laporan ada di $OUT/."
    echo "Kembalikan V2 ke kondisi sebelum migrasi bila perlu: gzip -dc $OUT/backup-v2-$TS.sql.gz | mysql -u root -p $DB_NAME"
    exit 1
fi

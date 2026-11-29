#!/usr/bin/env bash
# Pulihkan database ke titik waktu tertentu (PITR) ke DATABASE BARU. Tidak pernah menimpa database produksi.
#
# Pakai:
#   ops/backup/restore-pitr.sh "2026-11-28 14:05:00"            # dump harian terakhir sebelum waktu itu + binlog
#   ops/backup/restore-pitr.sh "2026-11-28 14:05:00" nama_db_baru
# Hasil: database baru berisi data persis sampai waktu tsb. Cek dulu isinya, baru putuskan langkah berikut (DR-PLAN.md).
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
trap 'fail "restore-pitr baris $LINENO: $BASH_COMMAND"' ERR

UNTIL="${1:?Isi waktu tujuan, mis. \"2026-11-28 14:05:00\"}"
date -d "$UNTIL" >/dev/null 2>&1 || fail "format waktu tidak dikenal: $UNTIL"
UNTIL_TS="$(date -d "$UNTIL" +%s)"
[ -n "$MYSQL_CONTAINER" ] && PROD_DB="$(docker exec "$MYSQL_CONTAINER" sh -c 'echo "$MYSQL_DATABASE"')" || PROD_DB="${DB_NAME}"
TARGET="${2:-${PROD_DB}_pulih_$(date -d "$UNTIL" +%Y%m%d_%H%M)}"
[ "$TARGET" = "$PROD_DB" ] && fail "tujuan sama dengan database produksi ($PROD_DB). Pilih nama lain; ganti produksi dilakukan manual sesuai DR-PLAN.md"
[[ "$TARGET" =~ ^[A-Za-z0-9_]+$ ]] || fail "nama database tujuan hanya huruf/angka/garis bawah"

# Dump harian terakhir yang dibuat SEBELUM waktu tujuan
DUMP_DIR=""
for d in $({ ls -1d "$BACKUP_ROOT"/daily/*/ "$BACKUP_ROOT"/weekly/*/ "$BACKUP_ROOT"/monthly/*/ "$BACKUP_ROOT"/yearly/*/ 2>/dev/null || true; } \
        | awk -F/ '{print $(NF-1)" "$0}' | sort | cut -d' ' -f2); do
    ts="$(date -d "$(basename "$d" | sed -E 's/^([0-9]{4}-[0-9]{2}-[0-9]{2})-([0-9]{2})([0-9]{2})$/\1 \2:\3/')" +%s 2>/dev/null || echo 0)"
    [ "$ts" -le "$UNTIL_TS" ] && [ "$ts" -gt 0 ] && DUMP_DIR="$d"
done
[ -n "$DUMP_DIR" ] || fail "tidak ada backup sebelum $UNTIL"
( cd "$DUMP_DIR" && sha256sum -c SHA256SUMS --quiet ) || fail "checksum backup $DUMP_DIR tidak cocok (file rusak)"
log "PITR → $TARGET dari $DUMP_DIR sampai $UNTIL"

sql "CREATE DATABASE \\\`$TARGET\\\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
gunzip -c "$DUMP_DIR/db.sql.gz" | mysql_exec "mysql $CRED $TARGET"

# Posisi binlog yang tercatat di kepala dump → putar ulang binlog sampai waktu tujuan
POS_LINE="$(gunzip -c "$DUMP_DIR/db.sql.gz" | head -60 | grep -E "CHANGE (MASTER|REPLICATION SOURCE) TO" || true)"
if [ -z "$POS_LINE" ]; then
    log "Dump tanpa posisi binlog: hasil = kondisi saat dump ($(basename "$DUMP_DIR")), tanpa putar ulang"
else
    START_FILE="$(echo "$POS_LINE" | grep -oE "LOG_FILE='[^']+'" | cut -d"'" -f2)"
    START_POS="$(echo "$POS_LINE" | grep -oE "LOG_POS=[0-9]+" | cut -d= -f2)"
    FILES=$(ls -1 "$BACKUP_ROOT/binlog/" | grep '\.gz$' | sed 's/\.gz$//' | sort | awk -v s="$START_FILE" '$0 >= s')
    [ -n "$FILES" ] || fail "binlog mulai $START_FILE tidak ada di $BACKUP_ROOT/binlog"
    TMP="/tmp/pitr-$$"
    if [ -n "$MYSQL_CONTAINER" ]; then docker exec "$MYSQL_CONTAINER" mkdir -p "$TMP"; else mkdir -p "$TMP"; fi
    LIST=""
    for f in $FILES; do
        if [ -n "$MYSQL_CONTAINER" ]; then gunzip -c "$BACKUP_ROOT/binlog/$f.gz" | docker exec -i "$MYSQL_CONTAINER" sh -c "cat > $TMP/$f"
        else gunzip -c "$BACKUP_ROOT/binlog/$f.gz" > "$TMP/$f"; fi
        LIST="$LIST $TMP/$f"
    done
    SRC_DB_IN_DUMP="$(gunzip -c "$DUMP_DIR/db.sql.gz" | head -40 | grep -oE 'Database: [A-Za-z0-9_]+' | head -1 | awk '{print $2}')"
    mysql_exec "mysqlbinlog --start-position=$START_POS --stop-datetime='$UNTIL' --database=$SRC_DB_IN_DUMP --rewrite-db='$SRC_DB_IN_DUMP->$TARGET' $LIST | mysql $CRED $TARGET"
    if [ -n "$MYSQL_CONTAINER" ]; then docker exec "$MYSQL_CONTAINER" rm -rf "$TMP"; else rm -rf "$TMP"; fi
fi

log "PITR selesai: database $TARGET = data sampai $UNTIL. Periksa, lalu ikuti DR-PLAN.md untuk memakainya."
echo "$TARGET"

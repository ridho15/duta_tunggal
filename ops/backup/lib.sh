#!/usr/bin/env bash
# Fungsi bersama skrip backup / pemulihan Duta Tunggal ERP. Dipanggil lewat `source`.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "$HERE/../.." && pwd)"
[ -f "$HERE/backup.env" ] && . "$HERE/backup.env"

BACKUP_ROOT="${BACKUP_ROOT:-$HOME/backup-dt}"
MYSQL_CONTAINER="${MYSQL_CONTAINER-duta-tunggal-mysql-8}"
DB_NAME="${DB_NAME:-}"
ALERT_WEBHOOK="${ALERT_WEBHOOK:-}"
LOG="$BACKUP_ROOT/backup.log"
mkdir -p "$BACKUP_ROOT/binlog"

log() { echo "[$(date '+%F %T')] $*" | tee -a "$LOG" >&2; }
fail() {
    log "GAGAL: $*"
    [ -n "$ALERT_WEBHOOK" ] && curl -fsS -m 10 -H 'Content-Type: application/json' \
        -d "{\"text\":\"Backup/DR Duta Tunggal GAGAL di $(hostname): $*\"}" "$ALERT_WEBHOOK" >/dev/null || true
    exit 1
}

if [ -n "$MYSQL_CONTAINER" ]; then
    # Kredensial root & nama DB dibaca dari environment container (tidak ada password di skrip / argumen host)
    CRED='-uroot -p"$MYSQL_ROOT_PASSWORD"'
    DBREF='"$MYSQL_DATABASE"'
    mysql_exec() { docker exec -i "$MYSQL_CONTAINER" sh -c "$1"; }
    read_file() { docker exec "$MYSQL_CONTAINER" cat "$1"; }
else
    CRED="--defaults-extra-file=${MYSQL_DEFAULTS_FILE:?isi MYSQL_DEFAULTS_FILE (file [client] chmod 600) untuk MySQL non-Docker}"
    DBREF="${DB_NAME:?isi DB_NAME untuk MySQL non-Docker}"
    mysql_exec() { sh -c "$1"; }
    read_file() { cat "$1"; }
fi

sql() { mysql_exec "mysql $CRED -N -e \"$1\"" | tr -d '\r'; }

# Salin binlog yang sudah ditutup (bukan yang sedang ditulis) ke BACKUP_ROOT/binlog. Dasar PITR.
sync_binlogs() {
    local enabled
    enabled="$(sql "SELECT @@log_bin")"
    if [ "$enabled" != "1" ]; then
        log "PERINGATAN: binlog MySQL mati, PITR tidak tersedia (lihat docs/ops/DR-PLAN.md bagian Binlog)"
        return 0
    fi
    sql "FLUSH BINARY LOGS" >/dev/null
    local dir current
    dir="$(sql "SELECT @@datadir")"
    current="$( (sql "SHOW BINARY LOG STATUS" 2>/dev/null || sql "SHOW MASTER STATUS") | awk 'NR==1{print $1}')"
    local f size
    while read -r f size; do
        [ -z "$f" ] || [ "$f" = "$current" ] && continue
        if [ -s "$BACKUP_ROOT/binlog/$f.gz" ]; then
            # Binlog yang sudah ditutup tak pernah berubah ukuran. Ukuran beda = penomoran di-reset (server baru /
            # RESET MASTER): salinan lama diarsipkan agar tidak dikira sama dan PITR tidak diam-diam kehilangan data.
            [ "$(cat "$BACKUP_ROOT/binlog/$f.size" 2>/dev/null)" = "$size" ] && continue
            local arch="$BACKUP_ROOT/binlog-arsip-$(date +%F-%H%M%S)"
            mkdir -p "$arch" && mv "$BACKUP_ROOT"/binlog/* "$arch"/ && log "PERINGATAN: penomoran binlog di-reset; salinan lama dipindah ke $arch"
        fi
        read_file "$dir$f" | gzip -9 > "$BACKUP_ROOT/binlog/$f.gz.part"
        mv "$BACKUP_ROOT/binlog/$f.gz.part" "$BACKUP_ROOT/binlog/$f.gz"
        echo "$size" > "$BACKUP_ROOT/binlog/$f.size"
    done < <(sql "SHOW BINARY LOGS" | awk '{print $1, $2}')
}

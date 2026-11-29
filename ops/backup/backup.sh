#!/usr/bin/env bash
# Backup harian Duta Tunggal ERP: dump penuh + binlog (PITR) + file upload, retensi bertingkat (LTR),
# salinan ke luar server (opsional, rclone). Hanya MEMBACA database produksi.
# Pakai: ops/backup/backup.sh   (konfigurasi: ops/backup/backup.env dari backup.env.example; jadwal: crontab.example)
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
KEEP_DAILY="${KEEP_DAILY:-14}"; KEEP_WEEKLY="${KEEP_WEEKLY:-8}"; KEEP_MONTHLY="${KEEP_MONTHLY:-24}"; KEEP_YEARLY="${KEEP_YEARLY:-10}"
STAMP="$(date +%F-%H%M)"
DAY_DIR="$BACKUP_ROOT/daily/$STAMP"
mkdir -p "$DAY_DIR" "$BACKUP_ROOT/weekly" "$BACKUP_ROOT/monthly" "$BACKUP_ROOT/yearly"
trap 'rm -rf "$DAY_DIR"; fail "backup baris $LINENO: $BASH_COMMAND"' ERR   # backup gagal tidak boleh tertinggal
log "Mulai backup $STAMP"

# 1. Dump penuh konsisten + posisi binlog di kepala file (titik awal PITR)
POS_FLAG="--source-data=2"
mysql_exec "mysqldump --help" 2>/dev/null | grep -q -- '--source-data' || POS_FLAG="--master-data=2"
[ "$(sql "SELECT @@log_bin")" = "1" ] || POS_FLAG=""
mysql_exec "mysqldump $CRED --single-transaction --quick --routines --triggers --events $POS_FLAG $DBREF" | gzip -9 > "$DAY_DIR/db.sql.gz"
gunzip -c "$DAY_DIR/db.sql.gz" | tail -1 | grep -q 'Dump completed' || fail "dump tidak lengkap"

# 2. Binlog
sync_binlogs

# 3. File upload (lampiran, foto, tanda tangan)
tar -czf "$DAY_DIR/storage.tar.gz" -C "$APP_DIR" storage/app

# 4. Checksum + info
( cd "$DAY_DIR" && sha256sum db.sql.gz storage.tar.gz > SHA256SUMS )
printf '{"created_at":"%s","host":"%s","git":"%s"}\n' "$(date -Iseconds)" "$(hostname)" "$(git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo -)" > "$DAY_DIR/info.json"

# 5. Retensi bertingkat (LTR): Minggu → weekly, tanggal 1 → monthly, 1 Januari → yearly (hardlink, tanpa salinan ganda)
[ "$(date +%u)" = "7" ] && cp -al "$DAY_DIR" "$BACKUP_ROOT/weekly/$STAMP"
[ "$(date +%d)" = "01" ] && cp -al "$DAY_DIR" "$BACKUP_ROOT/monthly/$STAMP"
[ "$(date +%m%d)" = "0101" ] && cp -al "$DAY_DIR" "$BACKUP_ROOT/yearly/$STAMP"
prune() { { ls -1d "$BACKUP_ROOT/$1"/*/ 2>/dev/null || true; } | sort | head -n -"$2" | xargs -r rm -rf; }
prune daily "$KEEP_DAILY"; prune weekly "$KEEP_WEEKLY"; prune monthly "$KEEP_MONTHLY"; prune yearly "$KEEP_YEARLY"
OLDEST="$({ ls -1d "$BACKUP_ROOT"/daily/*/ 2>/dev/null || true; } | sort | head -1)"
find "$BACKUP_ROOT/binlog" -name '*.gz' ! -newer "$OLDEST" -delete   # binlog sebelum dump tertua tak diperlukan

# 6. Salinan ke luar server
if [ -n "${RCLONE_REMOTE:-}" ]; then
    rclone copy "$BACKUP_ROOT" "$RCLONE_REMOTE" --exclude 'backup.log' --transfers 2 >>"$LOG" 2>&1 || fail "salin ke $RCLONE_REMOTE gagal"
fi

date -Iseconds > "$BACKUP_ROOT/LAST_SUCCESS"   # dibaca health check aplikasi (umur backup)
log "Selesai: $(du -sh "$DAY_DIR" | cut -f1) di $DAY_DIR"

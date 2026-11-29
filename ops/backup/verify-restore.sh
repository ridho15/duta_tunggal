#!/usr/bin/env bash
# Latihan pemulihan (DR exercise) otomatis: pulihkan backup terakhir ke database SEMENTARA, cocokkan isi dengan
# produksi, catat lama pemulihan (RTO), lalu hapus database sementara. Produksi hanya dibaca.
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
trap 'fail "verify-restore baris $LINENO: $BASH_COMMAND"' ERR

LATEST="$({ ls -1d "$BACKUP_ROOT"/daily/*/ 2>/dev/null || true; } | sort | tail -1)"
[ -n "$LATEST" ] || fail "belum ada backup harian"
( cd "$LATEST" && sha256sum -c SHA256SUMS --quiet ) || fail "checksum $LATEST tidak cocok"
SCRATCH="dr_latihan_$(date +%Y%m%d%H%M)"
START=$(date +%s)
sql "CREATE DATABASE \\\`$SCRATCH\\\`"
gunzip -c "$LATEST/db.sql.gz" | mysql_exec "mysql $CRED $SCRATCH"
ELAPSED=$(( $(date +%s) - START ))

PROD="$( [ -n "$MYSQL_CONTAINER" ] && docker exec "$MYSQL_CONTAINER" sh -c 'echo "$MYSQL_DATABASE"' || echo "$DB_NAME")"
REPORT="$BACKUP_ROOT/dr-exercise-$(date +%F).txt"
{
    echo "Latihan DR $(date '+%F %T') di $(hostname)"
    echo "Backup: $LATEST"
    echo "Lama pemulihan database (RTO teknis): ${ELAPSED} detik"
    echo "Tabel di backup: $(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$SCRATCH'")"
    echo "Tabel di produksi: $(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$PROD'")"
    echo "Jumlah baris (backup / produksi saat ini; produksi boleh lebih banyak karena transaksi setelah backup):"
    for t in users invoices invoice_items journal_entries inventory_stocks stock_movements customers products; do
        b="$(sql "SELECT COUNT(*) FROM \\\`$SCRATCH\\\`.\\\`$t\\\`" 2>/dev/null || echo -)"
        p="$(sql "SELECT COUNT(*) FROM \\\`$PROD\\\`.\\\`$t\\\`" 2>/dev/null || echo -)"
        printf '  %-20s %10s / %s\n' "$t" "$b" "$p"
    done
    echo "Saldo jurnal seimbang di backup: $(sql "SELECT IF(ABS(SUM(debit)-SUM(credit))<1,'YA','TIDAK') FROM \\\`$SCRATCH\\\`.journal_entries" 2>/dev/null || echo -)"
} | tee "$REPORT" >&2

sql "DROP DATABASE \\\`$SCRATCH\\\`"
date -Iseconds > "$BACKUP_ROOT/LAST_DR_TEST"
log "Latihan DR selesai (${ELAPSED} dtk), laporan: $REPORT"

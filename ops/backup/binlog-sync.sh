#!/usr/bin/env bash
# Salin binlog tiap jam (RPO <= 1 jam). Hanya membaca; aman dijalankan kapan saja.
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
trap 'fail "binlog-sync baris $LINENO"' ERR
sync_binlogs
[ -n "${RCLONE_REMOTE:-}" ] && rclone copy "$BACKUP_ROOT/binlog" "$RCLONE_REMOTE/binlog" >>"$LOG" 2>&1 || true

#!/usr/bin/env bash
# Deploy Duta Tunggal ERP di server produksi. Dijalankan lewat SSH oleh .github/workflows/deploy.yml
# (atau manual: APP_DIR=/path/app BRANCH=main bash ops/deploy.sh).
# Urutan: cek repo bersih → backup DB → maintenance → git fast-forward → composer → migrate → bersihkan cache → online → cek boot.
set -Eeuo pipefail

APP_DIR="${APP_DIR:?APP_DIR wajib diisi: folder aplikasi di server}"
BRANCH="${BRANCH:-main}"
PHP="${DEPLOY_PHP:-php}"
COMPOSER="${DEPLOY_COMPOSER:-composer}"
KEEP_BACKUPS="${KEEP_BACKUPS:-10}"
RUN_MIGRATE="${DEPLOY_RUN_MIGRATE:-1}"

run_composer() {
    if [ "$COMPOSER" = "composer" ] && [ "$PHP" != "php" ] && command -v composer >/dev/null 2>&1; then
        "$PHP" "$(command -v composer)" "$@"
    else
        "$COMPOSER" "$@"
    fi
}

say() { printf '[deploy %s] %s\n' "$(date +%H:%M:%S)" "$*"; }
die() { say "GAGAL: $*"; exit 1; }

cd "$APP_DIR" || die "folder $APP_DIR tidak ada. Solusi: isi secret DEPLOY_PATH dengan folder aplikasi yang benar."
[ -f artisan ] || die "$APP_DIR bukan folder Laravel (artisan tidak ada). Solusi: periksa DEPLOY_PATH."
command -v "$PHP" >/dev/null || die "perintah PHP '$PHP' tidak ditemukan. Solusi: isi variable DEPLOY_PHP, mis. /usr/local/bin/php84."

# 1. Perubahan lokal di server tidak boleh tertimpa diam-diam (kecuali .htaccess cPanel)
STASHED_HTACCESS=0
cleanup_stash() {
    if [ "$STASHED_HTACCESS" = "1" ]; then
        git stash pop --quiet >/dev/null 2>&1 || true
        STASHED_HTACCESS=0
    fi
}
trap cleanup_stash EXIT

NON_HT_CHANGES="$(git status --porcelain --untracked-files=no -- ':!.htaccess' ':!public/.htaccess')"
if [ -n "$NON_HT_CHANGES" ]; then
    echo "$NON_HT_CHANGES" | head -20
    die "ada file yang diubah langsung di server. Solusi: commit/pindahkan perubahan itu ke repo dulu, atau 'git stash' bila tidak dipakai."
fi
HT_FILES="$(git diff --name-only -- .htaccess public/.htaccess)"
if [ -n "$HT_FILES" ]; then
    git stash push --quiet -m "pre-deploy-htaccess" -- $HT_FILES
    STASHED_HTACCESS=1
    say "Perubahan .htaccess cPanel diamankan sementara (stash)."
fi

PREV="$(git rev-parse HEAD)"
git fetch --quiet origin "$BRANCH" || die "git fetch origin $BRANCH gagal. Solusi: pastikan server bisa akses GitHub (deploy key / token) dan branch ada."
TARGET="$(git rev-parse FETCH_HEAD)"
if [ "$PREV" = "$TARGET" ]; then
    say "Sudah versi terbaru ($(git rev-parse --short HEAD)). Tetap jalankan migrate & bersihkan cache."
fi
git merge-base --is-ancestor "$PREV" "$TARGET" || die "branch $BRANCH tidak lanjutan dari versi server ($(git rev-parse --short "$PREV")). Solusi: gabungkan versi server ke $BRANCH dulu, jangan paksa timpa."

# 2. Backup database sebelum migrate (dibaca dari .env server)
envval() { { grep -E "^$1=" .env || true; } | tail -1 | cut -d= -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
if [ "${DEPLOY_SKIP_BACKUP:-0}" != "1" ]; then
    command -v mysqldump >/dev/null || die "mysqldump tidak ada. Solusi: pasang mysql-client, atau set DEPLOY_SKIP_BACKUP=1 bila backup sudah dijalankan cara lain."
    mkdir -p storage/backups/predeploy
    OUT="storage/backups/predeploy/$(date +%F-%H%M%S)-$(git rev-parse --short "$PREV").sql.gz"
    DB_HOST_V="$(envval DB_HOST)"; DB_PORT_V="$(envval DB_PORT)"; DB_NAME_V="$(envval DB_DATABASE)"
    IGNORE_OPTS=()
    for tbl in ${DEPLOY_DUMP_IGNORE_TABLES:-legacy_transaction_archives transaction_archives}; do
        IGNORE_OPTS+=(--ignore-table="${DB_NAME_V}.${tbl}")
    done
    COL_STATS_OPT=()
    if mysqldump --help 2>/dev/null | grep -q 'column-statistics'; then
        COL_STATS_OPT=(--column-statistics=0)
    fi
    MYSQL_PWD="$(envval DB_PASSWORD)" mysqldump --single-transaction --quick --no-tablespaces \
        "${COL_STATS_OPT[@]}" \
        --max-allowed-packet="${DEPLOY_DUMP_MAX_PACKET:-512M}" \
        "${IGNORE_OPTS[@]}" \
        -h "${DB_HOST_V:-127.0.0.1}" -P "${DB_PORT_V:-3306}" -u "$(envval DB_USERNAME)" "$DB_NAME_V" | gzip -1 > "$OUT" \
        || die "backup database gagal. Solusi: cek DB_* di .env server dan hak akses user DB untuk mysqldump."
    gunzip -c "$OUT" | tail -1 | grep -q 'Dump completed' || die "file backup $OUT tidak lengkap. Deploy dibatalkan sebelum ada perubahan."
    say "Backup DB: $OUT ($(du -h "$OUT" | cut -f1))"
    ls -1t storage/backups/predeploy/*.sql.gz 2>/dev/null | tail -n +"$((KEEP_BACKUPS + 1))" | xargs -r rm -f
fi

# 3. Maintenance mode; apa pun yang gagal setelah ini, aplikasi dinyalakan kembali
"$PHP" artisan down --retry=30 >/dev/null || true
MIGRATED=0
on_error() {
    "$PHP" artisan up >/dev/null 2>&1 || true
    if [ "$MIGRATED" = "0" ] && [ "$(git rev-parse HEAD)" != "$PREV" ]; then
        git reset --quiet --hard "$PREV" && run_composer install --no-dev --no-interaction --no-scripts --quiet >/dev/null 2>&1 || true
        say "Kode dikembalikan ke $(git rev-parse --short "$PREV") karena gagal sebelum migrate."
    fi
    if [ "$STASHED_HTACCESS" = "1" ]; then
        git stash pop --quiet >/dev/null 2>&1 || true
    fi
    say "GAGAL di baris $1: $2"
}
trap 'on_error $LINENO "$BASH_COMMAND"' ERR

git merge --quiet --ff-only "$TARGET"
say "Kode: $(git rev-parse --short "$PREV") → $(git rev-parse --short HEAD)"
git log --oneline "$PREV..HEAD" | head -30

run_composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --quiet
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
"$PHP" artisan package:discover --ansi >/dev/null
cleanup_stash
if [ "$RUN_MIGRATE" = "1" ]; then
    MIGRATED=1
    "$PHP" artisan migrate --force
else
    say "Migration dilewati (DEPLOY_RUN_MIGRATE=0)."
fi
"$PHP" artisan optimize:clear

trap - ERR
"$PHP" artisan up
"$PHP" artisan about --only=environment >/dev/null || die "aplikasi gagal boot setelah deploy. Solusi: cek storage/logs/laravel.log; backup DB ada di storage/backups/predeploy."
say "Selesai. Versi aktif $(git rev-parse --short HEAD)."

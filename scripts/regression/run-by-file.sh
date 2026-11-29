#!/usr/bin/env bash
# Jalankan tes per file (satu proses per file) lalu simpan ringkasan "file | Tests: ...".
# Pakai: scripts/regression/run-by-file.sh <db_name> <list_file> <out_file>
# Paralel: belah daftar (split -n r/6 -d all.txt part) lalu jalankan satu proses per DB tes
# (duta_tunggal_test, _2 ... _6) — DB yang sama tidak boleh dipakai dua proses sekaligus.
set -u
DB="${1:?db}"; LIST="${2:?list}"; OUT="${3:?out}"
cd "$(dirname "$0")/../.." || exit 1
: > "$OUT"
while read -r f; do
  [ -n "$f" ] && [ -e "$f" ] || continue
  r=$(DB_DATABASE="$DB" timeout 600 php artisan test "$f" 2>&1 | grep -E "Tests:" | tail -1)
  echo "$f | $r" >> "$OUT"
done < "$LIST"

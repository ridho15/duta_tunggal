#!/usr/bin/env bash
# Bandingkan dua hasil run-by-file.sh (sebelum vs sesudah). Tampilkan file yang hasilnya berbeda.
# Pakai: scripts/regression/compare.sh before.txt after.txt
norm() { sed -E 's/ +/ /g; s/\([0-9]+ assertions\)//; s/, [0-9]+ skipped//' "$1" | sort; }
join -t'|' <(norm "$1") <(norm "$2") | awk -F'|' '$2!=$3{print "BEDA:" $0}'
join -v2 -t'|' <(norm "$1") <(norm "$2") | sed 's/^/BARU: /'

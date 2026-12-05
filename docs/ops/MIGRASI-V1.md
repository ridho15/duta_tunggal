# Migrasi V1 (dutatunggal.com) ke V2

Yang dimigrasi hanya dua database V1 dutatunggal.com:

| File dump | Database sementara | Tabel | Masuk ke V2 |
|---|---|---|---|
| `n1605981_inventory.sql` | `inventory` | `knr_*` | cabang & gudang sesuai toko/gudang V1 pusat |
| `n1605981_inventorycab.sql` | `inventory_cab` | `dtm_*` | cabang & gudang sesuai toko/gudang V1 cabang |

Target diambil dari V1 sendiri: toko V1 → cabang V2 dengan kode = kode toko (atau nama sama), tempat stok toko → gudang V2 toko itu, setiap gudang V1 yang berisi stok atau dirujuk dokumen → gudang V2 sendiri di cabang yang sama. Yang belum ada dibuat dari data V1 saat `--execute` (pengecekan menulis "BELUM ADA"). `LEGACY_V1_PUSAT_CABANG_ID/_GUDANG_ID` dan `LEGACY_V1_CABANG_CABANG_ID/_GUDANG_ID` di `.env` hanya diisi bila toko V1 harus masuk ke cabang/gudang V2 lain.

Database lain (nepelindo, starmed, smd, dtk, ecommerce, panel_duta_tunggal) tidak dimigrasi; script menolak folder yang berisi dump lain.

## Satu klik

Di server V2, dari folder aplikasi di dalam container app:

```bash
docker exec -it duta-tunggal-app-php83 bash
export MYSQL_ROOT_PASSWORD='...'      # password root MySQL V2, tidak disimpan
bash scripts/migrate-v1.sh /folder/berisi/dump
```

Script menjalankan berurutan dan berhenti di langkah pertama yang gagal (pesan selalu berisi penyebab dan solusi):

1. Cek folder: harus berisi tepat dua dump di atas (`.sql` atau `.sql.gz`).
2. Backup database V2 ke `storage/app/migrasi-v1/backup-v2-<waktu>.sql.gz` dan cek backup lengkap.
3. Muat dump ke database sementara `inventory` dan `inventory_cab` (selalu dimuat ulang dari file terbaru; akhir file dan jumlah tabel dicek; database lain dengan nama sama ditolak), beri hak baca ke user aplikasi.
4. Pengecekan tanpa menulis: `php artisan legacy:migrasi-v1` (target cabang/gudang, kolom wajib, kode ganda, stok V2 yang akan diganti, jumlah baris per tabel, rencana master data).
5. Developer mengetik `MIGRASI` untuk lanjut.
6. Eksekusi `php artisan legacy:migrasi-v1 --execute`, lalu pencocokan V1 vs V2.

Laporan setiap jalan tersimpan di `storage/app/migrasi-v1/laporan-*.txt`. Kirim laporan eksekusi ke Ko Handy.

## Isi eksekusi

1. Master data per sumber (cabang dulu, pusat terakhir: kode yang sama memakai data pusat): kategori, satuan, customer, supplier, produk, saldo stok gudang target.
2. Arsip: setiap baris setiap tabel V1 disalin utuh ke `legacy_transaction_archives` (kolom password/token tidak disalin). Ini jaminan tidak ada data hilang: data V1 yang tidak punya tempat di modul V2 tetap bisa dibaca dari arsip.
3. Dokumen dibangun ulang di modul V2 dari arsip: permintaan barang (OR), quotation, sales order, invoice penjualan + piutang + penerimaan, purchase order, invoice pembelian + hutang + pembayaran, mutasi stok, penyesuaian stok. Nomor dokumen memakai awalan `LEGACY-`.
4. Pencocokan: jumlah baris arsip per tabel, kode master, kategori per produk, stok per barang dan saldo awal kartu stok, jumlah dokumen, total invoice, pembayaran, sisa piutang, qty diterima. Setiap baris `SELISIH` harus dijelaskan sebelum V2 dipakai operasional.

Aturan yang dipakai (angka V1 selalu jadi patokan):
- Invoice penjualan dibuat hanya untuk penjualan V1 yang sudah difakturkan atau dibayar; invoice pembelian hanya untuk pembelian yang barangnya sudah diterima.
- PO lama dicatat sudah diterima sesuai qty V1, jadi tidak bisa diterima ulang di V2.
- Dokumen hasil migrasi (nomor `LEGACY-`) tidak membuat jurnal. Pembayaran baru atas invoice lama di V2 hanya menjurnal pembayarannya.
- Kode barang/supplier/customer yang ada di pusat dan cabang memakai data pusat (nama, harga, pajak) dan tanpa cabang (terlihat di semua cabang); kode yang hanya ada di satu sumber milik cabang sumber itu. Data cabang tetap ada di arsip.
- HPP produk dan nilai saldo awal tanpa PPN: `cost` V1 produk Inklusif dibagi (1 + PPN%), sama dengan penerimaan barang V2.
- `percent_limit` V1 (harga jual minimum dalam % harga jual) → Harga Batas V2 = 100 − percent_limit (diskon maksimal %; 0 = tanpa diskon).
- Stok dipesan (booking) V1 tidak dipindah sebagai reservasi; pesanan yang masih berjalan diinput ulang di V2.

Semua langkah aman diulang: data dicari lewat kode / pasangan sumber + id V1, tidak dobel.

## Sebelum hari migrasi

1. Latihan dulu di server staging dengan dump terbaru; baca laporan sampai semua `COCOK`.
2. Tentukan tanggal potong (cut-off): V1 dibekukan (tidak ada transaksi baru) sejak dump diambil sampai V2 dipakai.
3. Baca bagian pengecekan: setiap toko/gudang V1 tertulis cabang/gudang V2 yang dipakai (cocok kode/nama) atau BELUM ADA (dibuat). Gudang V2 yang cocok tetapi sudah berisi stok V2 bukan hasil migrasi ditolak, kecuali `LEGACY_V1_IZINKAN_GUDANG_BERISI=1` (stok barang yang sama diganti saldo V1). Dua tempat V1 tidak boleh ke gudang yang sama.
4. Saldo awal akuntansi (kas, bank, piutang, hutang, persediaan per tanggal cut-off) diinput lewat jurnal saldo awal di V2 oleh Accounting. Migrasi tidak membuat jurnal dari V1 karena V1 tidak punya buku besar.
5. Retur V1 ("Retur Semua") dibuatkan draf Nota Kredit. Untuk menerbitkannya (pilih Kembalikan uang / Jadikan saldo customer) `.env` harus berisi `SALES_CONTROLS_CREDIT_NOTES=true`, lalu `php artisan config:clear`.
6. Foto/lampiran V1 (folder upload) disalin terpisah bila diperlukan; isi arsip menyimpan nama filenya.

## Kembali ke kondisi sebelum migrasi

```bash
gzip -dc storage/app/migrasi-v1/backup-v2-<waktu>.sql.gz | mysql -u root -p <nama_database_v2>
```

Database `inventory` dan `inventory_cab` boleh dihapus setelah V2 berjalan normal dan laporan disetujui; simpan file dump aslinya.

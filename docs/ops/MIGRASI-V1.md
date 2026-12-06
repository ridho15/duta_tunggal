# Migrasi V1 (dutatunggal.com) ke V2

Yang dimigrasi hanya dua database V1 dutatunggal.com:

| File dump | Database sementara | Tabel | Masuk ke V2 |
|---|---|---|---|
| `n1605981_inventory.sql` | `inventory` | `knr_*` | cabang & gudang sesuai toko/gudang V1 pusat |
| `n1605981_inventorycab.sql` | `inventory_cab` | `dtm_*` | cabang & gudang sesuai toko/gudang V1 cabang |

Target diambil dari V1 sendiri; satu database V1 bisa berisi beberapa toko (tabel `stores`):
- Setiap toko V1 yang dipakai data (stok tidak 0, dokumen penjualan/pembelian/quotation/kas/permintaan/mutasi/penyesuaian, atau `store_id` produk/gudang) → cabang V2 sendiri: kode = kode toko, atau nama sama bila tidak ada toko V1 lain bernama sama. Toko yang hanya punya baris stok 0 tidak dibuat (pengecekan menulis "tidak dipakai data, tidak dibuat").
- Kode toko sama di `inventory` dan `inventory_cab` = satu cabang hanya bila namanya juga sama; kode sama dengan nama berbeda ditolak dengan solusi.
- Tempat toko (`store#N`) → gudang V2 di cabang toko N. Gudang V1 (`warehouse#W`) yang berisi stok atau dirujuk dokumen → gudang V2 sendiri di cabang toko pemiliknya: `warehouses.store_id` (cabang), atau untuk `knr_warehouses` (tanpa `store_id`) **toko utama** sumber itu = toko dengan baris stok + dokumen terbanyak (ditulis di pengecekan). Bila salah, timpa per gudang: `LEGACY_V1_GUDANG_TOKO="inventory:warehouse#3=store#1,inventory:warehouse#5=store#2"` lalu `php artisan config:clear`. Gudang V1 Tidak Aktif → gudang V2 tidak aktif.
- Kode gudang V2 unik: bila kode gudang V1 sudah dipakai gudang cabang lain, gudang baru diberi kode `<kode cabang>-<kode V1>` (ditulis di pengecekan).
- Dokumen masuk cabang tokonya: penjualan/invoice/penerimaan dari `sales.store_id`, pembelian/invoice/pembayaran dari `purchases.store_id` (cabang) atau toko pemilik `purchases.location` (pusat), quotation dari `quotations.store_id`, permintaan/mutasi/penyesuaian dari tempatnya. Dokumen tanpa toko/tempat (mis. quotation pusat) → toko utama.

Yang belum ada dibuat dari data V1 saat `--execute` (pengecekan menulis "BELUM ADA"). `LEGACY_V1_PUSAT_CABANG_ID/_GUDANG_ID` dan `LEGACY_V1_CABANG_CABANG_ID/_GUDANG_ID` di `.env` hanya berlaku bila sumber itu memakai satu toko.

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
4. Pencocokan: jumlah baris arsip per tabel, kode master, kategori per produk, stok per barang dan saldo awal kartu stok per tempat V1, jumlah SO/PO per cabang, jumlah dokumen, total invoice, pembayaran, sisa piutang, qty diterima. Setiap baris `SELISIH` harus dijelaskan sebelum V2 dipakai operasional.

Aturan yang dipakai (angka V1 selalu jadi patokan):
- Invoice penjualan dibuat hanya untuk penjualan V1 yang sudah difakturkan atau dibayar; invoice pembelian hanya untuk pembelian yang barangnya sudah diterima.
- PO lama dicatat sudah diterima sesuai qty V1, jadi tidak bisa diterima ulang di V2.
- Dokumen hasil migrasi (nomor `LEGACY-`) tidak membuat jurnal. Pembayaran baru atas invoice lama di V2 hanya menjurnal pembayarannya.
- Satu produk V2 per kode (SKU = kode V1). Kode ganda dalam satu database (dtm: satu baris per toko): data master dari baris yang memegang stok, bila tidak ada baris id terbesar; jumlah kode yang berbeda nama/harga/pajak/batas harga/HPP antar baris ditulis di laporan. Kode yang ada di pusat dan cabang memakai data pusat. Semua baris tetap ada di arsip.
- Cabang produk = cabang satu-satunya yang memakai kode itu (produk dtm per `store_id`; produk pusat dipakai semua toko pusat yang terpakai); dipakai lebih dari satu cabang = tanpa cabang (terlihat di semua cabang). Customer/supplier tidak punya toko pemilik di V1 (`from_store_id` = toko yang diwakili), jadi ikut semua toko sumbernya: tanpa cabang bila sumber memakai beberapa toko.
- Kategori salinan per toko (dtm `product_categories.store_id`) dengan nama, kode dan markup sama = satu kategori V2.
- Saldo stok per tempat V1 → gudang V2-nya; nilainya memakai HPP baris produk toko pemilik tempat itu.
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

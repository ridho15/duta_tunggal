# Landed cost v2: biaya pembelian per Invoice Pembelian + REF + tagihan vendor

Sumber: sketsa Ko Handy "SKETCH_PEMBELIAN_UPDATED_30_NOV_2026" + jawaban WA 1 Des 2026. Menggantikan menu "Biaya Landed Cost"
per GR (v1, 29 Nov, belum pernah di-deploy ke produksi).

## Aturan bisnis (dari Ko Handy)
1. **AVERAGING.** Biaya menaikkan harga perolehan (HPP rata-rata) stok yang masih ada dan baru terasa di HPP penjualan berikutnya.
   Penjualan yang sudah lewat tidak diubah. Bila stok produk sudah habis, biayanya langsung ke HPP penjualan (tidak ada yang menyerap).
2. **Dasar serapan = produk di Invoice Pembelian.** Persen serap per produk = amount barang ÷ total amount barang invoice (A+B+C);
   serapan per produk = total biaya (D+E+F+G+H) × persen; per pcs = serapan ÷ qty; HPP setelah serapan = unit price + per pcs.
   Contoh sketsa: A 100 × 1.000, B 1.000 × 90, C 1 × 5.000, biaya 500+800+500+300+100 = 2.200 → A 51,28% = 1.128,21 → 11,28/pcs →
   1.011,28; B 553,85 → 0,5538/pcs → 90,55; C 56,41 → 5.056,41 (sketsa menulis #VALUE!, error Excel).
3. **Step 1, biaya dari supplier barang (D handling, E sea freight)** diisi di invoice pembelian supplier itu sendiri, ikut hutang
   supplier di invoice itu, dan **masuk HPP** (bukan beban).
4. **Step 2, biaya pihak ke-3 (F, G, H)** diisi per transaksi biaya pada invoice pembelian, **tanpa vendor**; tiap transaksi mendapat
   **nomor REF otomatis**. 1 REF = 1 transaksi biaya (deskripsi + nominal). Biaya boleh ditambahkan belakangan (mis. biaya notul)
   **sampai invoice pembelian LUNAS**; setelah lunas tidak bisa ditambah.
5. **Step 3, hutang vendor hanya bisa dibuat dari REF.** Pilih vendor, pilih 1..n REF yang belum ditagih (seorang vendor bisa menagih
   2-3 REF dalam satu tagihan), nominal tiap REF ditarik otomatis (tidak bisa diubah, sinkron), PPN diinput bila ada.
6. **PPh 23** hanya dipotong saat pembayaran (Pembayaran Hutang, sudah ada), tidak mengubah besar hutang vendor.
7. **Kurs** = kurs transaksi barang (kurs invoice pembelian) bila biaya dalam mata uang invoice; IDR = 1.

## Pencatatan
- Akun penampung: **2100.20 Biaya Pembelian Belum Ditagih** (Liability, induk 2100), `config('coa.purchase_cost_unbilled')`.
- Step 1 (D/E di invoice supplier): saat invoice diposting, bagian biaya "masuk HPP" didebit ke 2100.20 (bukan beban 6100);
  lalu serapan: Dr Persediaan (atau HPP bila stok habis) / Cr 2100.20. Net 2100.20 = 0 untuk D/E.
- Step 2 (REF pihak ke-3): Dr Persediaan / HPP (serapan, averaging) / Cr 2100.20 (= hutang biaya belum ditagih).
  Baris "tidak masuk HPP" (jarang): Dr akun beban pilihan / Cr 2100.20.
- Step 3 (tagihan vendor): Dr 2100.20 (Σ nominal REF) + Dr PPN Masukan / Cr Hutang Dagang 2110 (vendor). Membuat Invoice
  (sumber = tagihan biaya) + AccountPayable + ageing, bisa dibayar di Pembayaran Hutang (PPh 23 saat bayar).
- Laporan/daftar: REF belum ditagih = saldo 2100.20 per REF.

## Batal
- REF belum ditagih & invoice pembelian belum lunas: boleh dibatalkan (jurnal dibalik, HPP stok diturunkan untuk stok yang masih ada).
- REF sudah ditagih: batalkan tagihan vendornya dulu (hanya bila belum dibayar), baru REF.

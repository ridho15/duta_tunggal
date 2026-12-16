<?php

/*
 * Jenis potongan saat Terima Pembayaran (keputusan Ko Handy 16 Des 2026). Kasir memilih jenis, akunnya tetap.
 * coa: kode akun yang dicoba berurutan; yang dipakai adalah akun aktif pertama yang bukan akun induk.
 * limited: nominal per invoice tidak boleh melebihi batas selisih di Pengaturan > Aturan Persetujuan.
 * reference: tampilkan isian No. Bukti Potong (boleh kosong, bisa diisi belakangan di detail penerimaan).
 * restricted: hanya Owner / Super Admin / Admin / Finance Manager yang boleh memakai jenis ini.
 * Selisih bayar / pembulatan (termasuk selisih ongkir yang ditanggung) tetap lewat centang "Selesaikan selisih ke Pembulatan".
 */
return [
    'types' => [
        'admin_bank' => ['label' => 'Biaya admin / transfer bank', 'coa' => ['8000.01'], 'limited' => true, 'reference' => false, 'restricted' => false],
        'pph23' => ['label' => 'PPh 23 dipotong customer', 'coa' => ['1170.03'], 'limited' => false, 'reference' => true, 'restricted' => false],
        'pph22' => ['label' => 'PPh 22 dipotong customer', 'coa' => ['1170.02'], 'limited' => false, 'reference' => true, 'restricted' => false],
        'sales_discount' => ['label' => 'Potongan penjualan', 'coa' => ['4110.10', '4110'], 'limited' => false, 'reference' => false, 'restricted' => true],
    ],
];

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sales Order dari Quotation langsung Approved?
    |--------------------------------------------------------------------------
    | false (default): SO dibuat berstatus Draft dan tetap melalui "Ajukan Persetujuan" ->
    |                  persetujuan Manajer Sales (anti-self-approval & batas nominal
    |                  ApprovalControlService berlaku).
    | true           : SO langsung Approved dengan approve_by = pembuat (perilaku lama aksi
    |                  tabel Quotation). Melewati persetujuan SO — hanya untuk bisnis yang
    |                  menganggap persetujuan Quotation sudah cukup.
    */
    'so_from_quotation_auto_approve' => (bool) env('SALES_SO_FROM_QUOTATION_AUTO_APPROVE', false),

    /*
    |--------------------------------------------------------------------------
    | Pembulatan baris penjualan (Fase 5B, keputusan D6)
    |--------------------------------------------------------------------------
    | Jumlah desimal untuk DPP dan PPN per baris (Quotation, SO, Invoice, PDF, laporan):
    | 2 (default) = selaras decimal(15,2) dan layar; 0 = rupiah bulat (perilaku lama TaxService).
    | Mengubah nilai ini hanya memengaruhi dokumen/jurnal BARU — invoice yang sudah terbit tidak dihitung ulang.
    | Perubahan kebijakan pembulatan PPN wajib disetujui akuntansi.
    */
    'line_rounding_decimals' => (int) env('SALES_LINE_ROUNDING_DECIMALS', 2),

    /*
    | Desimal DPP & PPN per baris FAKTUR PENJUALAN (catatan akuntansi 24 Nov 2026): 0 = rupiah bulat, sama dengan data yang
    | diunggah ke Coretax, sehingga jurnal Penjualan & PPN Keluaran tidak bersen. Hanya faktur baru; faktur lama tidak dihitung ulang.
    */
    'invoice_rounding_decimals' => (int) env('SALES_INVOICE_ROUNDING_DECIMALS', 0),

    /*
    |--------------------------------------------------------------------------
    | Kontrol stok & pengiriman (T2 — docs/PLAN-T2-STOK-PENGIRIMAN.md)
    |--------------------------------------------------------------------------
    | SEMUA flag default false → perilaku lama utuh sampai dihidupkan bertahap (urutan di §9 rencana):
    |   ledger                : buku besar reservasi tunggal; reservasi DO DIKONSUMSI saat Dikirim (memperbaiki reservasi yatim),
    |                           gerakan stok pengiriman idempoten.
    |   strict_dispatch       : DeliveryOrderTransitions (satu pintu status), jadwal wajib Mulai dulu, larangan stok negatif
    |                           saat Dikirim, gagal-kirim mengembalikan stok, aksi Kirim/Diterima/Batalkan.
    |   reserve_on_so_approve : reservasi stok sejak SO Approved (dipindahkan ke DO saat DO disetujui).
    |   block_short_approval  : approve SO stok kurang DIBLOKIR kecuali backorder beralasan.
    */
    /*
    |--------------------------------------------------------------------------
    | Invoice penjualan (UAT 13 Okt 2026, B25)
    |--------------------------------------------------------------------------
    |   auto_on_do_complete : invoice terbit otomatis saat DO diselesaikan (perilaku LAMA). Default mati:
    |                         invoice dibuat manual dari Surat Jalan (Customer → SO → centang SJ).
    */
    'invoice' => [
        'auto_on_do_complete' => (bool) env('SALES_INVOICE_AUTO_ON_DO_COMPLETE', false),
    ],

    'stock' => [
        'ledger' => (bool) env('SALES_STOCK_LEDGER', false),
        'strict_dispatch' => (bool) env('SALES_STOCK_STRICT_DISPATCH', false),
        'reserve_on_so_approve' => (bool) env('SALES_STOCK_RESERVE_ON_SO_APPROVE', false),
        'block_short_approval' => (bool) env('SALES_STOCK_BLOCK_SHORT_APPROVAL', false),
        // Alur ketat: DO hanya boleh dikirim / selesai bila sudah memiliki Surat Jalan (SJ) yang terbit
        'require_surat_jalan' => (bool) env('SALES_STOCK_REQUIRE_SURAT_JALAN', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kontrol internal & penomoran (T3/T4 — docs/PLAN-T3-T4-PENJUALAN.md)
    |--------------------------------------------------------------------------
    | SEMUA flag default false → perilaku lama utuh sampai dihidupkan bertahap (urutan di §7 rencana):
    |   approval_rules       : penegakan aturan persetujuan (ambang & peran dari tabel approval_rules) DI SERVICE untuk Quotation & SO,
    |                          pemisahan tugas Quotation, override Owner/Super Admin wajib alasan + tercatat.
    |   credit_policy        : kebijakan kredit per tipe (D7/D28) dengan paparan = piutang + SO belum ditagih.
    |   doc_lock             : DocumentLock sebagai sumber tunggal kunci dokumen (policy, aksi Filament, API).
    |   accounting_settings  : akun jurnal alur penjualan dibaca dari Pengaturan Akuntansi (fallback config/coa.php).
    |   central_numbering    : DocumentNumberService + document_sequences untuk semua dokumen penjualan (dan kode customer CUST-00001).
    |   customer_dedup        : pembuatan customer menolak duplikat (NIK/NPWP sama, atau nama+telepon sama) kecuali override beralasan.
    */
    'controls' => [
        // Retur net sales (Ko Handy, 14 Des 2026): Nota Kredit retur yang tanggalnya satu periode (bulan) dengan invoice
        // mengurangi akun Penjualan invoice (bukan Retur Penjualan) dan memberi Invoice Pengganti netto <invoice>-01, -02.
        // Retur beda periode tetap versi lengkap: Invoice + Nota Retur (akun Retur Penjualan).
        // Titipan SO COD (Ko Handy 14 Des 2026): default TIDAK dikunci dan TIDAK otomatis melunasi invoice.
        // Verifikasi kasir hanya memastikan saldo titip cukup; pelunasan lewat Terima Pembayaran metode Titipan.
        // true = perilaku lama (saldo dicadangkan untuk SO, invoice COD lunas otomatis dari cadangan).
        'cod_deposit_lock' => (bool) env('SALES_COD_DEPOSIT_LOCK', false),
        'net_sales_same_period_return' => (bool) env('SALES_NET_SALES_SAME_PERIOD_RETURN', true),
        'approval_rules' => (bool) env('SALES_CONTROLS_APPROVAL_RULES', false),
        'credit_policy' => (bool) env('SALES_CONTROLS_CREDIT_POLICY', false),
        'doc_lock' => (bool) env('SALES_CONTROLS_DOC_LOCK', false),
        'accounting_settings' => (bool) env('SALES_CONTROLS_ACCOUNTING_SETTINGS', false),
        'central_numbering' => (bool) env('SALES_CONTROLS_CENTRAL_NUMBERING', false),
        // Nota Kredit (T5): pembatalan invoice, koreksi sebagian, retur dengan jalur uang — jurnal balik penjualan/PPN, piutang, Deposit
        'credit_notes' => (bool) env('SALES_CONTROLS_CREDIT_NOTES', false),
        // Dedup saat membuat customer (NIK/NPWP sama, atau nama+telepon sama) — semua form lewat CustomerService::create (T4.2, X10)
        'customer_dedup' => (bool) env('SALES_CONTROLS_CUSTOMER_DEDUP', false),
        // Masa transisi (keputusan Owner 7 Des 2026, diperpanjang Rey 12 Des sampai 31 Des): invoice migrasi V1 (LEGACY-) tidak dihitung saat cek kredit SO,
        // karena pembayarannya tidak tercatat di V1. Berlaku sampai akhir tanggal ini; perpanjang lewat env, kosongkan untuk mematikan.
        'ignore_legacy_ar_until' => env('SALES_CREDIT_IGNORE_LEGACY_AR_UNTIL', '2026-12-31'),
    ],

];

<?php

/*
|--------------------------------------------------------------------------
| Katalog Hak Akses (Peran & Hak Akses, keputusan Ko Handy 27 Nov 2026)
|--------------------------------------------------------------------------
| Bahasa awam: Menu → Halaman → Aksi. Satu centang = satu kunci akses "{halaman}.{aksi}" (mis. penjualan.so.approve).
|
| Per halaman:
|   label    : nama di layar
|   prefix   : awalan nama route halaman ini (route "{prefix}.{akhiran}")
|   subject  : nama izin teknis lama (Spatie), dipakai untuk akses bawaan & disinkronkan saat checklist disimpan
|   bypass   : true bila controller lama meloloskan peran/kelompok tanpa izin teknis (akses bawaan = ikut menu)
|   actions  : [kunci => [label, akhiran route[], izin teknis lama[] opsional]]
|              view   = Lihat (menu tampil & halaman bisa dibuka); akhiran route yang tidak terdaftar ikut "view".
|              create/update/delete = Tambah/Ubah/Hapus; lainnya = tombol khusus.
|   extra_prefixes : awalan route lain yang ikut halaman ini ([awalan => aksi default]).
|
| Export/Import Excel/CSV: HANYA Owner/Super Admin (tidak ada di checklist), lihat Access::canExportImport().
*/

$crud = fn (string $s) => [
    'view' => ['Lihat', ['index', 'show'], ["view any {$s}", "view {$s}"]],
    'create' => ['Tambah', ['create', 'store'], ["create {$s}"]],
    'update' => ['Ubah', ['edit', 'update'], ["update {$s}"]],
    'delete' => ['Hapus', ['destroy'], ["delete {$s}"]],
];

return [
    // Peran yang SELALU punya akses penuh & satu-satunya yang boleh mengatur peran / export-import.
    'super_roles' => ['Owner', 'Super Admin'],

    // Pencarian bersama yang dipakai banyak halaman (combobox customer / produk / supplier): tidak diatur checklist,
    // tetap dijaga aturan izin lama di controller-nya.
    // Data Master (Produk, Customer, Supplier, Cabang, Gudang, Kategori, Satuan, Armada, Mata Uang, Pajak) hanya untuk
    // tingkat manajer (keputusan Ko Handy 27 Nov 2026). Peran lain tidak mendapat centang bawaan; peran duplikat ikut peran asalnya.
    'master_data_roles' => ['Admin', 'Sales Manager', 'Purchasing Manager', 'Inventory Manager', 'Finance Manager'],

    // Aksi yang hanya boleh dimiliki peran tertentu (+ super_roles; peran duplikat dinilai dari peran asalnya), walau dicentang.
    // Putuskan selisih terima mutasi: keputusan Ko Handy 4 Des 2026.
    'limited_actions' => [
        'gudang.transfer.resolve' => ['Inventory Manager'],
        // PPN 0% saat buat invoice (customer fasilitas bebas PPN: kawasan berikat, BUMN, bendahara negara): Ko Handy 5 Des 2026.
        'penjualan.invoices.ppn' => ['Accounting', 'Finance Manager', 'Admin Keuangan'],
    ],

    // Aksi yang bawaannya hanya tercentang untuk peran ini (+ super_roles; peran duplikat dinilai dari peran asalnya).
    // Beda dengan limited_actions: peran lain tetap boleh dicentang manual di Peran & Hak Akses.
    // HPP, margin & ringkasan nilai Laporan Penjualan: Owner/Super Admin, Finance Manager, Akunting (Ko Handy 16 Des 2026;
    // 15 Des sempat "hanya owner dulu"); peran lain dicentang manual.
    'action_default_roles' => [
        'penjualan.laporan.margin' => ['Finance Manager', 'Accounting'],
        'penjualan.so.credit-override' => ['Finance Manager'],
        'laporan.bypass.view' => [],
        'gudang.opname.system-qty' => [],
        'penjualan.quotations.approve-below-floor' => [],
        // Penyetuju Nota Kredit (Ko Handy 30 Des 2026): Sales Manager & Finance; peran lain ditunjuk lewat centang.
        'penjualan.credit-notes.approve' => ['Sales Manager', 'Finance Manager'],
        // Export / Import Excel: Ko Handy 16 Des 2026 (akunting & finance via centang)
        'data.transfer.export' => ['Finance Manager', 'Accounting'],
        'data.transfer.import' => ['Finance Manager', 'Accounting'],
        // Batalkan Faktur Penjualan (Ko Handy 12 Des 2026): bawaan Finance Manager (+ Owner/Super Admin); peran lain dicentang manual.
        'penjualan.invoices.cancel' => ['Finance Manager'],
    ],

    // Voucher Penerimaan Kas/Bank: pencatat penerimaan (mis. kasir) mencetak voucher miliknya; peran ini + Owner/Super Admin
    // boleh mencetak semua (keputusan Ko Handy 27 Nov 2026).
    'receipt_voucher_all_roles' => ['Finance Manager'],

    // Route yang secara kerja milik halaman lain (nama route => kunci akses). Konfirmasi stok DO dikerjakan gudang (Checker).
    'route_overrides' => [
        'penjualan.do.confirmStock' => 'gudang.kiriman.confirm',
    ],

    'shared_prefixes' => ['penjualan.customers', 'pembelian.products', 'pembelian.suppliers', 'pembelian.product-details', 'pembelian.supplier-details'],

    // Akhiran route export / import Excel-CSV di SEMUA halaman: khusus Owner / Super Admin (keputusan Ko Handy 27 Nov 2026).
    'export_route_suffixes' => ['excel', 'export', 'download-excel', 'csv', 'import', 'import-store', 'import-template', 'template'],

    'sections' => [
        'penjualan' => [
            'label' => 'Penjualan',
            'pages' => [
                'penjualan.quotations' => [
                    'label' => 'Penawaran Harga', 'prefix' => 'penjualan.quotations', 'subject' => 'quotation',
                    'actions' => array_merge($crud('quotation'), [
                        'update' => ['Ubah', ['edit', 'update', 'revision'], ['update quotation']],
                        'request_approve' => ['Ajukan Approve', ['requestApprove'], ['request-approve quotation']],
                        'approve' => ['Approve / Tolak', ['approve', 'reject'], ['approve quotation', 'reject quotation']],
                        // Harga efektif di bawah batas (customer biasa: harga batas; Tipe 2 / Tipe 3: harga tipenya; 17 Des 2026)
                        // atau tempo berbeda dari Master Customer (29 Des 2026). Mencentang ini otomatis memberi "Approve / Tolak".
                        'approve-below-floor' => ['Setujui harga / tempo di luar batas', [], ['approve below-floor quotation']],
                        'convert' => ['Jadikan SO', ['convertToSaleOrder'], ['create sales order']],
                        'print' => ['Cetak', ['pdf'], ['view quotation']],
                    ]),
                ],
                'penjualan.so' => [
                    'label' => 'Pesanan Penjualan (SO)', 'prefix' => 'penjualan.so', 'subject' => 'sales order',
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'products.search'], ['view any sales order', 'view sales order']],
                        'create' => ['Tambah', ['create', 'store'], ['create sales order']],
                        'update' => ['Ubah Draft', ['edit', 'update'], ['update sales order']],
                        'approve' => ['Approve / Tolak', ['approve', 'reject', 'cashier-verify'], ['response sales order']],
                        'cancel' => ['Batalkan / Revisi SO', ['cancel', 'revise'], ['update sales order']],
                        'complete' => ['Selesai', ['complete'], ['update sales order']],
                        // Ko Handy 16 Des 2026: siapa yang boleh menyetujui SO walau plafon terlampaui / ada tagihan lewat tempo
                        'credit-override' => ['Bypass SO (setujui walau lewat limit / lewat tempo)', []],
                    ],
                ],
                'penjualan.do' => [
                    'label' => 'Perintah Kirim (DO)', 'prefix' => 'penjualan.do', 'subject' => 'delivery order', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show'], ['view any delivery order', 'view delivery order']],
                        'create' => ['Buat DO', ['create', 'store'], ['create delivery order']],
                        'send' => ['Kirim', ['send'], ['update delivery order', 'response delivery order']],
                        'cancel' => ['Batalkan / Minta Batal', ['cancel', 'request-cancel'], ['update delivery order']],
                        'print' => ['Cetak', ['pdf'], ['view delivery order']],
                    ],
                ],
                'penjualan.sj' => [
                    'label' => 'Surat Jalan', 'prefix' => 'penjualan.sj', 'subject' => 'surat jalan', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show'], ['view any surat jalan', 'view surat jalan']],
                        'create' => ['Buat SJ', ['create', 'store'], ['create surat jalan']],
                        'cancel' => ['Batalkan', ['cancel'], ['update surat jalan']],
                        'print' => ['Cetak', ['pdf'], ['view surat jalan']],
                    ],
                ],
                'penjualan.schedules' => [
                    'label' => 'Jadwal Kirim', 'prefix' => 'penjualan.schedules', 'subject' => 'delivery schedule', 'bypass' => true,
                    'actions' => array_merge($crud('delivery schedule'), [
                        'create' => ['Tambah', ['create', 'store', 'quickDriver', 'quickVehicle'], ['create delivery schedule']],
                        'process' => ['Mulai / Selesai / Gagal', ['start', 'complete', 'fail'], ['update delivery schedule']],
                        'cancel' => ['Batalkan', ['cancel'], ['update delivery schedule']],
                        'print' => ['Cetak', ['pdf'], ['view delivery schedule']],
                    ]),
                ],
                'penjualan.invoices' => [
                    'label' => 'Invoice Penjualan', 'prefix' => 'penjualan.invoices', 'subject' => 'invoice',
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show'], ['view any invoice', 'view invoice']],
                        'create' => ['Buat Invoice', ['create', 'store'], ['create invoice']],
                        'update' => ['Ubah / No. Faktur Pajak', ['edit', 'updateTaxNumber'], ['update invoice']],
                        'print' => ['Cetak', ['pdf'], ['view invoice']],
                        'ppn' => ['Ubah PPN jadi 0% (bebas PPN)', []],
                        'cancel' => ['Batalkan Faktur', ['cancel'], ['update invoice']],
                    ],
                ],
                // File impor Faktur Pajak Coretax (Des 2026): bawaan peran yang bisa membuka Invoice Penjualan
                'penjualan.coretax' => [
                    'label' => 'Ekspor Faktur Pajak (Coretax)', 'prefix' => 'penjualan.coretax', 'subject' => 'invoice',
                    'default_from' => ['penjualan.invoices'],
                    'actions' => [
                        'view' => ['Lihat', ['index'], ['view any invoice']],
                        'download' => ['Unduh file Coretax', ['download'], ['view any invoice']],
                        'settings' => ['Atur kode satuan ongkir, kode PPN 0% & pengecualian', ['settings', 'facility', 'exclusions'], ['update invoice']],
                    ],
                ],
                'penjualan.receipts' => [
                    'label' => 'Terima Pembayaran', 'prefix' => 'penjualan.receipts', 'subject' => 'customer receipt',
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'customerInvoices'], ['view any customer receipt', 'view customer receipt']],
                        'create' => ['Catat Penerimaan', ['create', 'store', 'withholding-reference'], ['create customer receipt']],
                        'cancel' => ['Batalkan', ['cancel', 'deposit-cancel-request', 'deposit-cancel-approve', 'deposit-cancel-reject'], ['update customer receipt']],
                        'refund' => ['Kembalikan Dana (Refund)', ['deposit-refund-request', 'deposit-refund-approve', 'deposit-refund-reject'], ['update customer receipt']],
                        'print' => ['Cetak Kwitansi', ['pdf'], ['view customer receipt']],
                        'voucher' => ['Cetak Voucher Penerimaan', ['voucher', 'deposit-voucher'], ['view customer receipt']],
                    ],
                ],
                // Daftar piutang per customer (7 Des 2026, permintaan akuntan): bawaan peran yang bisa membuka Terima Pembayaran / Invoice
                'penjualan.piutang' => [
                    'label' => 'Piutang Customer', 'prefix' => 'penjualan.piutang', 'subject' => 'customer receipt',
                    'default_from' => ['penjualan.receipts', 'penjualan.invoices'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show'], ['view any customer receipt', 'view any invoice']],
                    ],
                ],
                'penjualan.returns' => [
                    'label' => 'Retur Penjualan', 'prefix' => 'penjualan.returns', 'subject' => 'customer return',
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'customerInvoices'], ['view any customer return', 'view customer return']],
                        'create' => ['Tambah', ['create', 'store'], ['create customer return']],
                        'approve' => ['Approve / Tolak', ['approve', 'reject'], ['update customer return']],
                        'process' => ['Terima Barang / QC / Selesaikan', ['markReceived', 'startQc', 'saveQc', 'complete'], ['update customer return']],
                        'print' => ['Cetak', ['pdf'], ['view customer return']],
                    ],
                ],
                'penjualan.credit-notes' => [
                    'label' => 'Nota Kredit', 'prefix' => 'penjualan.credit-notes', 'subject' => 'credit note', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'customerInvoices', 'invoiceDetails'], ['view any credit note', 'view credit note']],
                        'create' => ['Tambah', ['create', 'store', 'fromReturn'], ['create credit note']],
                        'delete' => ['Hapus Draft', ['destroy'], ['delete credit note']],
                        // Tanpa izin teknis lama: CreditNotePolicy::mayIssue membaca centang ini ("approve credit note" juga membuka Void).
                        'approve' => ['Setujui & Terbitkan', ['issue', 'updateTaxDocument'], []],
                        'void' => ['Void', ['void'], ['update credit note']],
                        'print' => ['Cetak', ['pdf', 'replacementPdf'], ['view credit note']],
                    ],
                ],
                'penjualan.laporan' => [
                    'label' => 'Laporan Penjualan', 'prefix' => 'penjualan.laporan', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                        // HPP, margin & laba kotor di halaman, PDF dan Excel (keputusan Ko Handy 15 Des 2026)
                        'margin' => ['Lihat HPP & Margin', []],
                    ],
                    'export_suffixes' => ['excel'],
                ],
            ],
        ],

        'gudang' => [
            'label' => 'Gudang & Stok',
            'pages' => [
                'gudang.kiriman' => [
                    'label' => 'Siapkan & Kirim', 'prefix' => 'gudang.kiriman', 'bypass' => true,
                    'extra_prefixes' => ['hp' => 'view'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'pickingList']],
                        'process' => ['Cek / Ubah Qty', ['check', 'submitCheck', 'editQty']],
                        // route penjualan.do.confirmStock (lihat route_overrides). Izin lama 'response delivery order' ikut diberikan
                        // agar centang = benar-benar bisa (DeliveryOrderController::canRespond).
                        'confirm' => ['Konfirmasi Stok DO', [], ['response delivery order']],
                        'retur' => ['Retur DO', ['retur', 'submitRetur']],
                    ],
                ],
                'gudang.retur-do' => [
                    'label' => 'Persetujuan Retur DO', 'prefix' => 'gudang.retur-do', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'approve' => ['Setujui / Tolak', ['approve', 'reject']],
                    ],
                ],
                'gudang.penerimaan' => [
                    'label' => 'Terima Barang', 'prefix' => 'gudang.penerimaan', 'subject' => 'purchase receipt',
                    'extra_prefixes' => ['pembelian.receipts' => 'view'],
                    'actions' => array_merge($crud('purchase receipt'), [
                        'view' => ['Lihat', ['index', 'show', 'po-items'], ['view any purchase receipt', 'view purchase receipt']],
                        'confirm' => ['Konfirmasi', ['confirm'], ['update purchase receipt']],
                        'void' => ['Void', ['void'], ['update purchase receipt']],
                        'print' => ['Cetak', ['pdf'], ['view purchase receipt']],
                    ]),
                ],
                'gudang.stok' => [
                    'label' => 'Cek Stok', 'prefix' => 'gudang.stok', 'subject' => 'inventory stock',
                    'extra_prefixes' => ['inventory-card' => 'view'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'card', 'inventory-card'], ['view any inventory stock', 'view inventory stock']],
                        'print' => ['Cetak Kartu Stok', ['card.pdf', 'inventory-card.pdf'], ['view inventory stock']],
                    ],
                    'export_suffixes' => ['card.excel'],
                ],
                'gudang.transfer' => [
                    'label' => 'Pindah Stok (Mutasi)', 'prefix' => 'gudang.transfer', 'subject' => 'stock transfer', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'available-products'], ['view any stock transfer', 'view stock transfer']],
                        'create' => ['Tambah', ['create', 'store'], ['create stock transfer']],
                        'update' => ['Ubah / Ajukan', ['edit', 'update', 'request', 'revert-draft'], ['update stock transfer', 'request stock transfer']],
                        'delete' => ['Hapus', ['destroy'], ['delete stock transfer']],
                        'approve' => ['Setujui / Tolak', ['approve', 'reject'], ['response stock transfer']],
                        'ship' => ['Kirim Barang', ['ship'], ['update stock transfer']],
                        'receive' => ['Terima Barang', ['receive'], ['update stock transfer']],
                        'close' => ['Tutup Sisa', ['close-remaining'], ['response stock transfer']],
                        'resolve' => ['Putuskan Selisih Terima (hanya Owner / Inventory Manager)', ['resolve-shortage'], ['response stock transfer']],
                        'void' => ['Void', ['void'], ['response stock transfer']],
                        'print' => ['Cetak', ['pdf'], ['view stock transfer']],
                    ],
                ],
                'gudang.opname' => [
                    'label' => 'Stock Opname', 'prefix' => 'gudang.opname', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show']],
                        'create' => ['Tambah', ['create', 'store']],
                        'process' => ['Hitung / Simpan / Selesai', ['start', 'save-progress', 'recount', 'complete', 'sheet', 'upload']],
                        // Ko Handy 19 Des 2026: penghitung buta stok sistem kecuali perannya dicentang
                        'system-qty' => ['Lihat stok sistem saat hitung', []],
                        'approve' => ['Setujui', ['approve']],
                        'cancel' => ['Batalkan', ['cancel']],
                        'delete' => ['Hapus', ['destroy']],
                        'print' => ['Cetak', ['pdf']],
                    ],
                    'export_suffixes' => ['excel'],
                ],
                'gudang.adjustment' => [
                    'label' => 'Penyesuaian Stok', 'prefix' => 'gudang.adjustment', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'products', 'raks', 'stock']],
                        'create' => ['Tambah', ['create', 'store']],
                        'update' => ['Ubah', ['edit', 'update']],
                        'delete' => ['Hapus', ['destroy']],
                        'approve' => ['Setujui / Tolak', ['approve', 'reject']],
                    ],
                ],
                'gudang.laporan' => [
                    'label' => 'Laporan Stok & Mutasi', 'prefix' => 'gudang.laporan', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                    ],
                    'export_suffixes' => ['excel'],
                ],
            ],
        ],

        'manufaktur' => [
            'label' => 'Manufaktur',
            'pages' => [
                'manufaktur.bom' => [
                    'label' => 'Resep Produksi (BOM)', 'prefix' => 'manufaktur.bom', 'subject' => 'bill of material', 'bypass' => true,
                    'actions' => array_merge($crud('bill of material'), [
                        'view' => ['Lihat', ['index', 'show', 'product-details', 'generate-code'], ['view any bill of material', 'view bill of material']],
                        'update' => ['Ubah / Aktif-Nonaktif', ['edit', 'update', 'toggle-active'], ['update bill of material']],
                        'print' => ['Cetak', ['pdf']],
                    ]),
                ],
                'manufaktur.spk' => [
                    'label' => 'Perintah Kerja (SPK)', 'prefix' => 'manufaktur.spk', 'subject' => 'manufacturing order', 'bypass' => true,
                    'actions' => array_merge($crud('manufacturing order'), [
                        'view' => ['Lihat', ['index', 'show', 'bom-details'], ['view any manufacturing order', 'view manufacturing order']],
                        'start' => ['Mulai', ['start'], ['update manufacturing order']],
                        'cancel' => ['Batalkan', ['cancel'], ['update manufacturing order']],
                        'print' => ['Cetak', ['pdf']],
                    ]),
                ],
                'manufaktur.material-issue' => [
                    'label' => 'Pengeluaran Bahan', 'prefix' => 'manufaktur.material-issue', 'subject' => 'material issue', 'bypass' => true,
                    'actions' => array_merge($crud('material issue'), [
                        'view' => ['Lihat', ['index', 'show', 'product-details', 'spk-materials'], ['view any material issue', 'view material issue']],
                        'approve' => ['Ajukan / Setujui / Tolak', ['submit-approval', 'confirm-warehouse', 'reject'], ['update material issue']],
                        'complete' => ['Selesaikan', ['complete'], ['update material issue']],
                        'cancel' => ['Batalkan / Void', ['cancel', 'void'], ['update material issue']],
                        'print' => ['Cetak', ['pdf']],
                    ]),
                ],
                'manufaktur.production' => [
                    'label' => 'Hasil Produksi', 'prefix' => 'manufaktur.production', 'subject' => 'production', 'bypass' => true,
                    'actions' => array_merge($crud('production'), [
                        'view' => ['Lihat', ['index', 'show', 'spk-details'], ['view any production', 'view production']],
                        'finish' => ['Selesai / Kembali Draft', ['finish', 'revert-draft'], ['update production']],
                        'print' => ['Cetak', ['pdf']],
                    ]),
                ],
                'manufaktur.pecah-satuan' => [
                    'label' => 'Pecah Satuan (Ecer)', 'prefix' => 'manufaktur.pecah-satuan', 'bypass' => true,
                    'default_from' => ['gudang.adjustment', 'manufaktur.production'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'products', 'raks', 'stock']],
                        'create' => ['Tambah', ['create', 'store']],
                    ],
                ],
                'manufaktur.qc' => [
                    'label' => 'QC Pabrik', 'prefix' => 'manufaktur.qc', 'subject' => 'quality control', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'raks'], ['view any quality control', 'view quality control']],
                        'create' => ['Tambah', ['create', 'store'], ['create quality control']],
                        'process' => ['Proses QC', ['process', 'process-form'], ['update quality control']],
                        'print' => ['Cetak', ['pdf']],
                    ],
                ],
            ],
        ],

        'pembelian' => [
            'label' => 'Pembelian',
            'pages' => [
                'pembelian.or' => [
                    'label' => 'Permintaan (OR)', 'prefix' => 'pembelian.or', 'subject' => 'order request', 'bypass' => true,
                    'actions' => array_merge($crud('order request'), [
                        'update' => ['Ubah / Ajukan', ['edit', 'update', 'request-approve'], ['update order request']],
                        'approve' => ['Setujui / Tolak', ['approve', 'reject'], ['response order request']],
                        'close' => ['Tutup', ['close'], ['update order request']],
                        'print' => ['Cetak', ['pdf']],
                    ]),
                ],
                'pembelian.po' => [
                    'label' => 'Pesanan Pembelian (PO)', 'prefix' => 'pembelian.po', 'subject' => 'purchase order',
                    'actions' => array_merge($crud('purchase order'), [
                        'update' => ['Ubah / Minta Tutup', ['edit', 'update', 'request-close'], ['update purchase order', 'request purchase order']],
                        'approve' => ['Approve', ['approve'], ['response purchase order']],
                        'cancel' => ['Batalkan / Tutup', ['cancel', 'close'], ['response purchase order']],
                        'print' => ['Cetak', ['pdf'], ['view purchase order']],
                    ]),
                ],
                'pembelian.invoices' => [
                    'label' => 'Invoice Pembelian', 'prefix' => 'pembelian.invoices', 'subject' => 'invoice',
                    'actions' => array_merge($crud('invoice'), [
                        'view' => ['Lihat', ['index', 'show', 'available-receipts', 'receipt-details'], ['view any invoice', 'view invoice']],
                        'post' => ['Terbitkan (Posting)', ['post'], ['update invoice']],
                        'cancel' => ['Batalkan', ['cancel'], ['update invoice']],
                        'print' => ['Cetak', ['pdf'], ['view invoice']],
                        'costs' => ['Biaya landed cost (tambah / batal REF)', ['costs.store', 'costs.cancel']],
                    ]),
                ],
                'pembelian.payments' => [
                    'label' => 'Pembayaran Hutang', 'prefix' => 'pembelian.payments', 'subject' => 'vendor payment',
                    'actions' => array_merge($crud('vendor payment'), [
                        'view' => ['Lihat', ['index', 'show', 'supplier-invoices'], ['view any vendor payment', 'view vendor payment']],
                        'post' => ['Posting', ['post'], ['update vendor payment']],
                        'cancel' => ['Batalkan', ['cancel'], ['update vendor payment']],
                        'print' => ['Cetak Voucher', ['pdf'], ['view vendor payment']],
                    ]),
                ],
                'pembelian.cost-bills' => [
                    'label' => 'Tagihan Biaya Vendor', 'prefix' => 'pembelian.cost-bills',
                    'default_from' => ['pembelian.invoices'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'supplier-search', 'ref-search']],
                        'create' => ['Buat & posting', ['create', 'store']],
                        'cancel' => ['Batalkan', ['cancel']],
                    ],
                ],
                'pembelian.non-goods-bills' => [
                    'label' => 'Tagihan Non-Barang', 'prefix' => 'pembelian.non-goods-bills',
                    'default_from' => ['pembelian.invoices'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'supplier-search']],
                        'create' => ['Buat & posting', ['create', 'store']],
                        'cancel' => ['Batalkan', ['cancel']],
                    ],
                ],
                'pembelian.returns' => [
                    'label' => 'Retur Pembelian', 'prefix' => 'pembelian.returns', 'subject' => 'purchase return',
                    'actions' => array_merge($crud('purchase return'), [
                        'view' => ['Lihat', ['index', 'show', 'receipt-items', 'supplier-receipts'], ['view any purchase return', 'view purchase return']],
                        'update' => ['Ubah / Ajukan', ['edit', 'update', 'submit'], ['update purchase return']],
                        'approve' => ['Setujui / Tolak / Penyelesaian', ['approve', 'reject', 'resolution'], ['update purchase return']],
                        'print' => ['Cetak', ['pdf'], ['view purchase return']],
                    ]),
                ],
                'pembelian.laporan' => [
                    'label' => 'Laporan Pembelian', 'prefix' => 'pembelian.laporan', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                    ],
                    'export_suffixes' => ['excel'],
                ],
            ],
        ],

        'keuangan' => [
            'label' => 'Keuangan',
            'pages' => [
                'keuangan.cashbank' => [
                    'label' => 'Kas & Bank', 'prefix' => 'keuangan.cashbank', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'transfer.show']],
                        'create' => ['Tambah / Transfer', ['create', 'store', 'transfer.create', 'transfer.store']],
                        'delete' => ['Hapus / Batalkan', ['destroy', 'transfer.destroy', 'transfer.cancel']],
                        'print' => ['Cetak Voucher', ['pdf', 'transfer.pdf']],
                    ],
                ],
                'keuangan.payment-request' => [
                    'label' => 'Permintaan Bayar', 'prefix' => 'keuangan.payment-requests',
                    'default_all' => true,   // semua peran boleh mengajukan; menyetujui & membayar tetap dibatasi aturan nominal/peran
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show']],
                        'create' => ['Buat / Ajukan', ['create', 'store', 'submit']],
                        'update' => ['Ubah Draf', ['edit', 'update']],
                        'approve' => ['Setujui / Tolak', ['approve', 'reject']],
                        'pay' => ['Bayar', ['pay']],
                        'cancel' => ['Batalkan', ['cancel']],
                        'print' => ['Cetak Voucher', ['pdf']],
                    ],
                ],
                'keuangan.journal' => [
                    'label' => 'Buku Besar & Jurnal', 'prefix' => 'keuangan.journal', 'subject' => 'journal entry', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show', 'ledger'], ['view any journal entry', 'view journal entry']],
                        'create' => ['Jurnal Manual', ['create', 'store'], ['create journal entry']],
                        'reverse' => ['Jurnal Balik', ['reverse'], ['update journal entry']],
                        'delete' => ['Hapus', ['destroy'], ['delete journal entry']],
                        'print' => ['Cetak', ['pdf'], ['view journal entry']],
                    ],
                ],
                'keuangan.period' => [
                    'label' => 'Tutup Buku', 'prefix' => 'keuangan.period', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'create' => ['Buat Periode', ['create', 'store']],
                        'close' => ['Tutup Periode', ['close', 'close.form']],
                        'reopen' => ['Buka Kembali', ['reopen']],
                        'delete' => ['Hapus', ['destroy']],
                    ],
                ],
                'master.coa' => [
                    'label' => 'Bagan Akun (COA)', 'prefix' => 'master.coa', 'subject' => 'chart of account', 'bypass' => true,
                    'extra_prefixes' => ['keuangan.coa' => 'view'],
                    'actions' => $crud('chart of account'),
                ],
                'keuangan.asset' => [
                    'label' => 'Aset Tetap', 'prefix' => 'keuangan.asset', 'subject' => 'asset', 'bypass' => true,
                    'actions' => array_merge($crud('asset'), [
                        'view' => ['Lihat', ['index', 'show', 'depreciation.index', 'disposal.index', 'disposal.show', 'transfer.index', 'transfer.show'], ['view any asset', 'view asset']],
                        'depreciation' => ['Penyusutan', ['calculate-depreciation', 'depreciation.process-monthly', 'depreciation.process-single', 'depreciation.reverse', 'post-acquisition-journal'], ['create asset depreciation']],
                        'disposal' => ['Pelepasan Aset', ['disposal.create', 'disposal.store', 'disposal.void'], ['create asset disposal']],
                        'transfer' => ['Mutasi Aset', ['transfer.create', 'transfer.store', 'transfer.approve', 'transfer.complete', 'transfer.cancel', 'transfer.void'], ['create asset transfer']],
                        'print' => ['Cetak', ['pdf', 'depreciation.pdf', 'disposal.pdf', 'transfer.pdf']],
                    ]),
                ],
                'laporan.financial' => [
                    'label' => 'Laporan Keuangan', 'prefix' => 'laporan.financial', 'bypass' => true,
                    'extra_prefixes' => ['reports' => 'view'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'balance-sheet', 'income-statement', 'trial-balance']],
                        'print' => ['Cetak PDF', ['balance-sheet.pdf', 'income-statement.pdf', 'trial-balance.pdf']],
                    ],
                ],
            ],
        ],

        'laporan' => [
            'label' => 'Pusat Laporan',
            'pages' => [
                // default_from: peran yang dulu bisa melihat halaman ini otomatis mendapat laporan baru (akses bawaan)
                'laporan.pusat' => [
                    'label' => 'Pusat Laporan', 'prefix' => 'laporan.pusat',
                    'default_from' => ['penjualan.laporan', 'pembelian.laporan', 'gudang.laporan', 'laporan.financial'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                // Gambaran usaha untuk owner: bawaan peran yang bisa membuka Laporan Keuangan
                'laporan.ringkasan-bisnis' => [
                    'label' => 'Ringkasan Bisnis', 'prefix' => 'laporan.ringkasan-bisnis',
                    'default_from' => ['laporan.financial'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                'laporan.laba-produk-customer' => [
                    'label' => 'Laba per Produk & Customer', 'prefix' => 'laporan.laba-produk-customer',
                    'default_from' => ['laporan.financial'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                'laporan.stok-lambat' => [
                    'label' => 'Modal Tertahan di Stok', 'prefix' => 'laporan.stok-lambat',
                    'default_from' => ['laporan.financial'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                // Ko Handy 16 Des 2026: hanya Owner/Super Admin, peran lain bila dicentang Owner
                'laporan.bypass' => [
                    'label' => 'Laporan Bypass / Pengecualian', 'prefix' => 'laporan.bypass',
                    'export_suffixes' => ['excel'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                // Ko Handy 19 Des 2026: barang terkirim (SJ terbit) yang belum jadi faktur penjualan
                'laporan.sj-belum-invoice' => [
                    'label' => 'Surat Jalan Belum Diinvoice', 'prefix' => 'laporan.sj-belum-invoice',
                    'default_from' => ['laporan.financial'],
                    'export_suffixes' => ['excel'],
                    'actions' => ['view' => ['Lihat', ['index']]],
                ],
                'laporan.penjualan-detail' => [
                    'label' => 'Detail Penjualan', 'prefix' => 'laporan.penjualan-detail',
                    'default_from' => ['penjualan.laporan'],
                    'export_suffixes' => ['excel'],
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                    ],
                ],
                'laporan.pembelian-detail' => [
                    'label' => 'Detail Pembelian', 'prefix' => 'laporan.pembelian-detail',
                    'default_from' => ['pembelian.laporan', 'pembelian.po'],
                    'export_suffixes' => ['excel'],
                    'actions' => [
                        'view' => ['Lihat', ['index', 'suppliers']],
                        'print' => ['Cetak PDF', ['pdf']],
                    ],
                ],
                'laporan.stok-terjual' => [
                    'label' => 'Stok Barang Terjual', 'prefix' => 'laporan.stok-terjual',
                    'default_from' => ['gudang.laporan', 'gudang.stok'],
                    'export_suffixes' => ['excel'],
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                    ],
                ],
                'laporan.cetak-produk' => [
                    'label' => 'Cetak Banyak Produk', 'prefix' => 'laporan.cetak-produk',
                    'manager_actions' => ['value'],   // harga pokok: bawaan hanya tingkat manajer (master_data_roles)
                    'default_from' => ['gudang.stok', 'gudang.laporan'],
                    'export_suffixes' => ['excel'],
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'print' => ['Cetak PDF', ['pdf']],
                        'value' => ['Lihat Nilai (Harga Pokok)', []],
                    ],
                ],
            ],
        ],

        'master' => [
            'label' => 'Data Master',
            'note' => 'Disarankan hanya untuk Owner, Super Admin, Admin, Manager, dan Finance Manager.',
            'pages' => [
                'master.products' => [
                    'label' => 'Produk', 'prefix' => 'master.products', 'subject' => 'product', 'bypass' => true,
                    'actions' => array_merge($crud('product'), [
                        'create' => ['Tambah', ['create', 'store', 'generate-sku'], ['create product']],
                        'update' => ['Ubah / Aktif-Nonaktif', ['edit', 'update', 'toggle-active'], ['update product']],
                    ]),
                ],
                'master.customers' => [
                    'label' => 'Customer', 'prefix' => 'master.customers', 'subject' => 'customer', 'bypass' => true,
                    'actions' => array_merge($crud('customer'), [
                        'create' => ['Tambah', ['create', 'store', 'check-duplicates', 'generate-code'], ['create customer']],
                    ]),
                ],
                'master.suppliers' => [
                    'label' => 'Supplier', 'prefix' => 'master.suppliers', 'subject' => 'supplier', 'bypass' => true,
                    'actions' => array_merge($crud('supplier'), [
                        'create' => ['Tambah', ['create', 'store', 'check-duplicates', 'generate-code'], ['create supplier']],
                        'update' => ['Ubah / Aktif-Nonaktif', ['edit', 'update', 'toggle-active'], ['update supplier']],
                        'merge' => ['Gabungkan Duplikat', ['merge'], ['update supplier']],
                    ]),
                ],
                'master.cabang' => ['label' => 'Cabang', 'prefix' => 'master.cabang', 'subject' => 'cabang', 'bypass' => true, 'actions' => $crud('cabang')],
                'master.gudang' => [
                    'label' => 'Gudang & Rak', 'prefix' => 'master.gudang', 'subject' => 'warehouse', 'bypass' => true,
                    'extra_prefixes' => ['master.rak' => 'update', 'gudang.warehouse-raks' => 'view'],
                    'actions' => $crud('warehouse'),
                ],
                'master.kategori' => ['label' => 'Kategori', 'prefix' => 'master.kategori', 'subject' => 'product category', 'bypass' => true, 'actions' => $crud('product category')],
                'master.satuan' => ['label' => 'Satuan', 'prefix' => 'master.satuan', 'subject' => 'unit of measure', 'bypass' => true, 'actions' => $crud('unit of measure')],
                'master.kendaraan' => [
                    'label' => 'Armada & Driver', 'prefix' => 'master.kendaraan', 'subject' => 'vehicle', 'bypass' => true,
                    'extra_prefixes' => ['master.driver' => null],   // null = aksi mengikuti akhiran route (index/create/…)
                    'actions' => $crud('vehicle'),
                ],
                'master.mata-uang' => ['label' => 'Mata Uang & Kurs', 'prefix' => 'master.mata-uang', 'subject' => 'currency', 'bypass' => true, 'actions' => $crud('currency')],
                'master.pajak' => ['label' => 'Tarif Pajak', 'prefix' => 'master.pajak', 'subject' => 'tax setting', 'bypass' => true, 'actions' => $crud('tax setting')],
            ],
        ],

        'pengaturan' => [
            'label' => 'Pengaturan',
            'pages' => [
                // Tombol "Export / Import data" di setiap halaman daftar + Excel laporan (akhiran route excel/export/import)
                'data.transfer' => [
                    'label' => 'Export / Import Excel', 'prefix' => 'data-transfer', 'bypass' => true,
                    'actions' => [
                        'export' => ['Export (unduh Excel/CSV halaman yang bisa dibuka)', []],
                        'import' => ['Import (unggah data master & buat dokumen baru dari Excel)', []],
                    ],
                ],
                'settings.users' => [
                    'label' => 'Pengguna', 'prefix' => 'settings.users', 'subject' => 'user', 'bypass' => true,
                    'actions' => array_merge($crud('user'), [
                        'update' => ['Ubah / Aktif-Nonaktif / Reset Password', ['edit', 'update', 'toggle-active', 'reset-password'], ['update user']],
                    ]),
                ],
                'settings.audit-trail' => [
                    'label' => 'Audit Trail', 'prefix' => 'settings.audit-trail', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index', 'show']],
                    ],
                ],
                'settings.approval-rules' => [
                    'label' => 'Aturan Persetujuan', 'prefix' => 'settings.approval-rules', 'bypass' => true,
                    'actions' => [
                        'view' => ['Lihat', ['index']],
                        'create' => ['Tambah', ['create', 'store']],
                        'update' => ['Ubah', ['edit', 'update']],
                    ],
                ],
            ],
        ],
    ],
];

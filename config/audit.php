<?php

// Label untuk halaman Audit Trail. Model yang tidak ada di sini memakai nama class yang dipisah per kata.
return [
    'modules' => [
        'AccountPayable' => 'Hutang', 'AccountReceivable' => 'Piutang', 'AccountingPeriod' => 'Periode Akuntansi',
        'AccountingSetting' => 'Pengaturan Akuntansi', 'AgeingSchedule' => 'Umur Piutang/Hutang', 'AppSetting' => 'Pengaturan Aplikasi',
        'ApprovalOverride' => 'Persetujuan Khusus', 'ApprovalRule' => 'Aturan Persetujuan', 'Asset' => 'Aset Tetap',
        'AssetDepreciation' => 'Penyusutan Aset', 'AssetDisposal' => 'Pelepasan Aset', 'AssetTransfer' => 'Pindah Aset',
        'BankReconciliation' => 'Rekonsiliasi Bank', 'BillOfMaterial' => 'Resep Produksi (BOM)', 'BillOfMaterialItem' => 'Bahan BOM',
        'Cabang' => 'Cabang', 'CashBankAccount' => 'Akun Kas & Bank', 'CashBankTransaction' => 'Transaksi Kas & Bank',
        'CashBankTransactionDetail' => 'Rincian Kas & Bank', 'CashBankTransfer' => 'Transfer Kas & Bank', 'ChartOfAccount' => 'Bagan Akun (COA)',
        'CostVariance' => 'Selisih Biaya', 'CreditNote' => 'Nota Kredit', 'CreditNoteItem' => 'Rincian Nota Kredit', 'Currency' => 'Mata Uang',
        'Customer' => 'Customer', 'CustomerReceipt' => 'Terima Pembayaran', 'CustomerReceiptItem' => 'Rincian Terima Pembayaran',
        'CustomerReturn' => 'Retur Penjualan', 'CustomerReturnItem' => 'Barang Retur Penjualan', 'DeliveryOrder' => 'Perintah Kirim (DO)',
        'DeliveryOrderItem' => 'Barang DO', 'DeliveryOrderLog' => 'Log DO', 'DeliverySchedule' => 'Jadwal Kirim', 'Deposit' => 'Deposit',
        'DepositLog' => 'Log Deposit', 'DocumentSignature' => 'Tanda Tangan Dokumen', 'Driver' => 'Driver', 'ExpenseRequest' => 'Permintaan Biaya',
        'ExpenseRequestLine' => 'Rincian Permintaan Biaya', 'InventoryStock' => 'Stok Gudang', 'Invoice' => 'Invoice', 'InvoiceItem' => 'Barang Invoice',
        'JournalEntry' => 'Jurnal', 'ManufacturingOrder' => 'Perintah Kerja (SPK)', 'MaterialIssue' => 'Pengeluaran Bahan',
        'MaterialIssueItem' => 'Barang Pengeluaran Bahan', 'OrderRequest' => 'Permintaan (OR)', 'OrderRequestItem' => 'Barang Permintaan (OR)',
        'OtherSale' => 'Penjualan Lain', 'PaymentRequest' => 'Permintaan Bayar', 'Permission' => 'Hak Akses', 'PosOrder' => 'Penjualan Kasir',
        'PosOrderItem' => 'Barang Penjualan Kasir', 'PosShift' => 'Shift Kasir', 'Product' => 'Produk', 'ProductCategory' => 'Kategori Produk',
        'ProductUnitConversion' => 'Konversi Satuan', 'Production' => 'Hasil Produksi', 'ProductionPlan' => 'Rencana Produksi',
        'PurchaseCostBill' => 'Tagihan Biaya Vendor', 'PurchaseOrder' => 'Pesanan Pembelian (PO)', 'PurchaseOrderItem' => 'Barang PO',
        'PurchaseReceipt' => 'Terima Barang', 'PurchaseReceiptItem' => 'Barang Terima Barang', 'PurchaseReturn' => 'Retur Pembelian',
        'PurchaseReturnItem' => 'Barang Retur Pembelian', 'QualityControl' => 'QC', 'QualityControlItem' => 'Barang QC', 'Quotation' => 'Penawaran Harga',
        'QuotationItem' => 'Barang Penawaran', 'Rak' => 'Rak', 'ReturnProduct' => 'Persetujuan Retur DO', 'Role' => 'Peran',
        'SaleOrder' => 'Pesanan Penjualan (SO)', 'SaleOrderItem' => 'Barang SO', 'StockAdjustment' => 'Penyesuaian Stok',
        'StockAdjustmentItem' => 'Barang Penyesuaian Stok', 'StockMovement' => 'Kartu Stok', 'StockOpname' => 'Stock Opname',
        'StockOpnameItem' => 'Barang Stock Opname', 'StockReservation' => 'Reservasi Stok', 'StockTransfer' => 'Pindah Stok',
        'StockTransferItem' => 'Barang Pindah Stok', 'Supplier' => 'Supplier', 'SuratJalan' => 'Surat Jalan', 'TaxSetting' => 'Tarif Pajak',
        'UnitOfMeasure' => 'Satuan', 'User' => 'Pengguna', 'Vehicle' => 'Armada', 'VendorPayment' => 'Pembayaran Hutang',
        'VendorPaymentDetail' => 'Rincian Pembayaran Hutang', 'VoucherRequest' => 'Permintaan Voucher', 'Warehouse' => 'Gudang',
        'WarehouseConfirmation' => 'Konfirmasi Gudang',
    ],

    'fields' => [
        'name' => 'Nama', 'nama' => 'Nama', 'code' => 'Kode', 'kode' => 'Kode', 'sku' => 'SKU', 'status' => 'Status',
        'cabang_id' => 'Cabang', 'warehouse_id' => 'Gudang', 'customer_id' => 'Customer', 'supplier_id' => 'Supplier',
        'product_id' => 'Produk', 'quantity' => 'Qty', 'qty' => 'Qty', 'price' => 'Harga', 'unit_price' => 'Harga satuan',
        'discount' => 'Diskon', 'total' => 'Total', 'total_amount' => 'Total', 'subtotal' => 'Subtotal', 'tax' => 'Pajak',
        'ppn_rate' => 'Tarif PPN', 'notes' => 'Catatan', 'note' => 'Catatan', 'description' => 'Keterangan',
        'cost_price' => 'HPP', 'sell_price' => 'Harga jual', 'harga_batas' => 'Harga batas', 'is_active' => 'Aktif',
        'email' => 'Email', 'phone' => 'Telepon', 'address' => 'Alamat', 'due_date' => 'Jatuh tempo', 'approved_by' => 'Disetujui oleh',
        'approved_at' => 'Waktu persetujuan', 'deleted_at' => 'Dihapus pada', 'created_at' => 'Dibuat pada',
        'updated_at' => 'Diubah pada', 'created_by' => 'Dibuat oleh', 'updated_by' => 'Diubah oleh', 'abbreviation' => 'Singkatan',
        'coretax_code' => 'Kode Coretax', 'uom_id' => 'Satuan', 'category_id' => 'Kategori', 'product_category_id' => 'Kategori',
        'currency_id' => 'Mata uang', 'user_id' => 'Pengguna', 'tanggal' => 'Tanggal', 'date' => 'Tanggal', 'type' => 'Jenis',
        'payment_status' => 'Status bayar', 'tempo_kredit' => 'Tempo kredit (hari)', 'credit_limit' => 'Limit kredit', 'npwp' => 'NPWP',
    ],

    // Field *_id yang namanya tidak sama dengan nama tabelnya (lainnya ditebak: customer_id → customers)
    'references' => [
        'uom_id' => 'unit_of_measures', 'unit_id' => 'unit_of_measures', 'coa_id' => 'chart_of_accounts', 'parent_id' => null,
        'user_id' => 'users', 'causer_id' => 'users', 'currency_id' => 'currencies', 'category_id' => 'product_categories',
        'product_category_id' => 'product_categories', 'tax_id' => 'tax_settings', 'rak_id' => 'raks',
        'from_warehouse_id' => 'warehouses', 'to_warehouse_id' => 'warehouses', 'cash_bank_account_id' => 'cash_bank_accounts',
    ],

    // Akhiran field → tabel (mis. sales_coa_id, inventory_coa_id → bagan akun)
    'reference_suffixes' => [
        '_coa_id' => 'chart_of_accounts', '_warehouse_id' => 'warehouses', '_user_id' => 'users', '_cabang_id' => 'cabangs',
    ],

    // Field yang dipakai sebagai nomor/nama data di daftar riwayat (urutan = prioritas)
    'record_label_fields' => [
        'so_number', 'po_number', 'invoice_number', 'quotation_number', 'number', 'receipt_number', 'do_number', 'sj_number',
        'request_number', 'transfer_number', 'adjustment_number', 'opname_number', 'return_number', 'payment_number', 'code',
        'kode', 'sku', 'name', 'nama',
    ],
];

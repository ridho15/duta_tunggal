<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks pencarian yang belum ada di skema (tabel anak tanpa indeks ke induknya, nomor dokumen tanpa indeks). Tanpa ini migrasi V1
 * (±165 rb penjualan) melambat kuadratik: setiap dokumen memindai seluruh tabel baris/arsip. Juga mempercepat halaman detail dokumen.
 * Hanya menambah indeks yang belum ada (kolom pertama indeks yang sama sudah ada = dilewati); turun = hapus indeks yang dibuat di sini.
 */
return new class extends Migration
{
    private const INDEXES = [
        'legacy_transaction_archives' => [['source_name', 'table_name', 'parent_legacy_id']],
        'sale_order_items' => [['sale_order_id']],
        'invoices' => [['invoice_number']],
        'purchase_order_items' => [['purchase_order_id']],
        'purchase_order_currencies' => [['purchase_order_id']],
        'purchase_receipts' => [['receipt_number']],
        'purchase_receipt_items' => [['purchase_receipt_id']],
        'customer_receipt_items' => [['invoice_id'], ['customer_receipt_id']],
        'vendor_payment_details' => [['invoice_id'], ['vendor_payment_id']],
        'stock_transfers' => [['transfer_number']],
        'stock_transfer_items' => [['stock_transfer_id']],
        'order_requests' => [['request_number']],
        'order_request_items' => [['order_request_id']],
        'quotation_items' => [['quotation_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($indexes as $columns) {
                if (! Schema::hasColumns($table, $columns) || $this->covered($table, $columns)) {
                    continue;
                }
                Schema::table($table, fn ($t) => $t->index($columns, $this->name($table, $columns)));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $this->name($table, $columns))) {
                    Schema::table($table, fn ($t) => $t->dropIndex($this->name($table, $columns)));
                }
            }
        }
    }

    /** Sudah ada indeks yang diawali kolom-kolom ini (mis. dari foreign key). */
    private function covered(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (array_slice($index['columns'], 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    private function name(string $table, array $columns): string
    {
        return substr('lgv1_' . $table . '_' . implode('_', $columns), 0, 60) . '_idx';
    }
};

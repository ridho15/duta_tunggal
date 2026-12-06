<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan penjualan, pembelian, stok, piutang/hutang dan keuangan menyaring dan menggabungkan tabel di kolom-kolom ini.
 * Setelah data V1 masuk (ratusan ribu baris) kolom tanpa indeks membuat setiap laporan membaca seluruh tabel.
 * Indeks hanya dibuat bila belum ada indeks lain yang diawali kolom yang sama (misalnya dari foreign key).
 */
return new class extends Migration
{
    private const INDEXES = [
        'invoice_items' => [['invoice_id'], ['product_id']],
        'invoices' => [['due_date'], ['status']],
        'sale_orders' => [['customer_id'], ['status', 'approve_at'], ['order_date']],
        'sale_order_items' => [['product_id']],
        'stock_movements' => [['product_id', 'warehouse_id', 'date'], ['warehouse_id']],
        'inventory_stocks' => [['warehouse_id']],
        'account_payables' => [['invoice_id'], ['supplier_id']],
        'journal_entries' => [['journal_type'], ['date']],
        'purchase_order_items' => [['product_id']],
        'purchase_receipts' => [['purchase_order_id'], ['receipt_date']],
        'purchase_receipt_items' => [['purchase_receipt_id'], ['product_id']],
        'delivery_order_items' => [['delivery_order_id'], ['sale_order_item_id']],
        'vendor_payment_details' => [['vendor_payment_id'], ['invoice_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $existing = collect(Schema::getIndexes($table))->map(fn ($i) => $i['columns']);
            foreach ($sets as $cols) {
                if (! Schema::hasColumns($table, $cols)) {
                    continue;
                }
                $covered = $existing->contains(fn ($c) => array_slice($c, 0, count($cols)) === $cols);
                if (! $covered) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($cols, $this->name($table, $cols)));
                    $existing->push($cols);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($sets as $cols) {
                if (Schema::hasIndex($table, $this->name($table, $cols))) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($this->name($table, $cols)));
                }
            }
        }
    }

    private function name(string $table, array $cols): string
    {
        return substr('rpt_' . $table . '_' . implode('_', $cols), 0, 60) . '_idx';
    }
};

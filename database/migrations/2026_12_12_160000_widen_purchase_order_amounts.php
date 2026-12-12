<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Total PO disimpan dalam Rupiah; decimal(20,10) hanya muat < Rp 10 miliar sehingga PO impor besar gagal disimpan
// (laporan 12 Des 2026: "Out of range value for column total_amount"). Diperlebar ke 18 digit bulat.
return new class extends Migration
{
    private array $columns = [
        'purchase_orders' => ['total_amount' => 'NOT NULL DEFAULT 0'],
        'purchase_order_items' => ['unit_price' => 'NOT NULL DEFAULT 0', 'original_unit_price' => 'NULL'],
        'invoice_items' => ['po_price' => 'NULL'],
    ];

    public function up(): void
    {
        $this->alter('decimal(28,10)');
    }

    public function down(): void
    {
        $this->alter('decimal(20,10)');
    }

    private function alter(string $type): void
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return;
        }
        foreach ($this->columns as $table => $cols) {
            foreach ($cols as $col => $null) {
                DB::statement("ALTER TABLE `{$table}` MODIFY `{$col}` {$type} {$null}");
            }
        }
    }
};

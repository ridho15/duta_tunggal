<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Harga satuan barang impor (valas USD) dapat memiliki 3-4 angka di belakang koma (mis. USD 5,505).
// Sebelumnya invoice_items.price masih decimal(18,2) sehingga USD 5,505 terpotong menjadi 5,51 saat simpan draft,
// memicu selisih PPV palsu saat edit/posting. Samakan presisi dengan invoice_items.po_price & purchase_order_items.unit_price.
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `invoice_items` MODIFY `price` DECIMAL(28,10) NOT NULL DEFAULT 0');
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `invoice_items` MODIFY `price` DECIMAL(18,2) NOT NULL DEFAULT 0');
    }
};

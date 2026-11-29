<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ongkos kirim faktur penjualan (Ko Handy 29 Nov 2026): diinput saat Sales Invoicing, masuk DPP dan dikenai PPN,
 * dicatat ke akun penjualan barang. Hanya faktur baru: faktur lama tetap memakai other_fee (akun beban kirim).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'shipping_dpp')) {
                $table->decimal('shipping_dpp', 18, 2)->default(0)->after('other_fee');
            }
            if (! Schema::hasColumn('invoices', 'shipping_tax')) {
                $table->decimal('shipping_tax', 18, 2)->default(0)->after('shipping_dpp');
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['shipping_dpp', 'shipping_tax']);
        });
    }
};

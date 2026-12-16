<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// No. Bukti Potong (ebupot) untuk rincian potongan PPh di Terima Pembayaran; boleh diisi belakangan (Ko Handy 16 Des 2026).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_receipt_items', 'reference')) {
            Schema::table('customer_receipt_items', function (Blueprint $table) {
                $table->string('reference', 100)->nullable()->after('coa_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customer_receipt_items', 'reference')) {
            Schema::table('customer_receipt_items', function (Blueprint $table) {
                $table->dropColumn('reference');
            });
        }
    }
};

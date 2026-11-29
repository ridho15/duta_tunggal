<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PPh 23 dipotong saat bayar (Ko Handy 29 Nov 2026): hutang vendor = biaya + PPN; saat bayar
 * Kas/Bank keluar = alokasi − PPh 23, selisihnya Utang PPh 23 (disetor ke negara). Hutang tetap lunas penuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_payment_details', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_payment_details', 'pph23_amount')) {
                $table->decimal('pph23_amount', 18, 2)->default(0)->after('amount_idr');
            }
        });
        Schema::table('vendor_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_payments', 'pph23_total')) {
                $table->decimal('pph23_total', 18, 2)->default(0)->after('total_payment_idr');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendor_payment_details', fn (Blueprint $t) => $t->dropColumn('pph23_amount'));
        Schema::table('vendor_payments', fn (Blueprint $t) => $t->dropColumn('pph23_total'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retur net sales (Ko Handy, 14 Des 2026): retur di periode yang sama dengan invoice mengurangi akun Penjualan
 * (bukan Retur Penjualan) dan menghasilkan Invoice Pengganti netto bernomor <invoice>-01, -02, dst.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->boolean('net_sales')->default(false)->after('type');
            $table->string('replacement_number', 80)->nullable()->after('net_sales')->index();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropIndex(['replacement_number']);
            $table->dropColumn(['net_sales', 'replacement_number']);
        });
    }
};

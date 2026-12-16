<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pecah Satuan (Ko Handy 16 Des 2026): barang hasil boleh masuk gudang lain dalam cabang yang sama.
 * warehouse_id tetap gudang asal; to_warehouse_id gudang tujuan (transaksi lama: sama dengan gudang asal).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unit_breakdowns', function (Blueprint $table) {
            $table->unsignedBigInteger('to_warehouse_id')->nullable()->after('warehouse_id');
        });
        DB::table('unit_breakdowns')->whereNull('to_warehouse_id')->update(['to_warehouse_id' => DB::raw('warehouse_id')]);
    }

    public function down(): void
    {
        Schema::table('unit_breakdowns', function (Blueprint $table) {
            $table->dropColumn('to_warehouse_id');
        });
    }
};

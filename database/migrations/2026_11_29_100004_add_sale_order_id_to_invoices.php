<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Faktur penjualan dari layar Blade (sejak 20 Okt 2026) disimpan dengan from_model_type = SuratJalan, sehingga laporan
 * penjualan yang hanya membaca from_model_type = SaleOrder tidak melihatnya. Kolom sale_order_id memberi satu jalur
 * pasti faktur → SO (→ customer) untuk semua jenis faktur penjualan. Diisi ulang dari data lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'sale_order_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->unsignedBigInteger('sale_order_id')->nullable()->after('from_model_id')->index();
            });
        }

        DB::table('invoices')->whereNull('sale_order_id')->where('from_model_type', 'App\\Models\\SaleOrder')
            ->update(['sale_order_id' => DB::raw('from_model_id')]);

        // Faktur dari Surat Jalan: SJ → DO → SO (satu faktur = satu SO, dijaga saat faktur dibuat)
        $map = DB::table('surat_jalan_delivery_orders as sjdo')
            ->join('delivery_sales_orders as dso', 'dso.delivery_order_id', '=', 'sjdo.delivery_order_id')
            ->groupBy('sjdo.surat_jalan_id')->selectRaw('sjdo.surat_jalan_id AS sj, MIN(dso.sales_order_id) AS so')->pluck('so', 'sj');
        DB::table('invoices')->whereNull('sale_order_id')->where('from_model_type', 'App\\Models\\SuratJalan')
            ->orderBy('id')->select(['id', 'from_model_id'])->chunkById(500, function ($rows) use ($map) {
                foreach ($rows as $row) {
                    if ($so = $map[$row->from_model_id] ?? null) {
                        DB::table('invoices')->where('id', $row->id)->update(['sale_order_id' => $so]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('sale_order_id'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menambahkan kode Barang/Jasa Coretax (6 digit) di master kategori produk
 * dan mengisi awal nilai kategori dari konsensus produk yang sudah berkode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            if (! Schema::hasColumn('product_categories', 'coretax_code')) {
                $table->string('coretax_code', 6)->nullable()->after('kode');
            }
        });

        // Isi awal coretax_code kategori dari kode valid terbanyak pada produk aktif di kategori tsb
        $rows = DB::table('products')
            ->select('product_category_id', 'coretax_code', DB::raw('COUNT(*) as cnt'))
            ->whereNull('deleted_at')
            ->whereNotNull('coretax_code')
            ->where('coretax_code', '!=', '')
            ->where('coretax_code', '!=', '000000')
            ->whereRaw("coretax_code REGEXP '^[0-9]{6}$'")
            ->groupBy('product_category_id', 'coretax_code')
            ->orderBy('product_category_id')
            ->orderByDesc('cnt')
            ->get();

        $bestPerCat = [];
        foreach ($rows as $row) {
            $bestPerCat[$row->product_category_id] ??= $row->coretax_code;
        }
        foreach ($bestPerCat as $catId => $code) {
            DB::table('product_categories')
                ->where('id', $catId)
                ->whereNull('coretax_code')
                ->update(['coretax_code' => $code]);
        }
    }

    public function down(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            if (Schema::hasColumn('product_categories', 'coretax_code')) {
                $table->dropColumn('coretax_code');
            }
        });
    }
};

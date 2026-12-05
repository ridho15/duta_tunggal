<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi V1 (keputusan Ko Handy 5 Des 2026):
 *  - customers/suppliers.cabang_id boleh kosong = dipakai semua cabang (Master Customer/Supplier sudah menampilkan cabang kosong
 *    ke semua cabang). Kode yang ada di V1 pusat dan V1 cabang diimpor tanpa cabang, sama seperti produk.
 *  - products.harga_batas desimal: diskon maksimal hasil V1 (100 − percent_limit) bisa pecahan, mis. 5,27%.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->unsignedBigInteger('cabang_id')->nullable()->change());
        Schema::table('suppliers', fn (Blueprint $table) => $table->unsignedBigInteger('cabang_id')->nullable()->change());
        Schema::table('products', fn (Blueprint $table) => $table->decimal('harga_batas', 18, 2)->default(0)->change());
    }

    public function down(): void
    {
        // Baris tanpa cabang tidak bisa dikembalikan ke NOT NULL tanpa memilih cabang; kolom dibiarkan nullable.
        Schema::table('products', fn (Blueprint $table) => $table->integer('harga_batas')->default(0)->change());
    }
};

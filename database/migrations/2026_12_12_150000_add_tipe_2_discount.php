<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Harga khusus "Tipe 2" (Rey 12 Des 2026): diskon % per kategori produk untuk customer yang dicentang Tipe 2.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_categories', 'diskon_tipe_2')) {
            Schema::table('product_categories', fn (Blueprint $t) => $t->decimal('diskon_tipe_2', 5, 2)->default(0)->after('kenaikan_harga'));
        }
        if (! Schema::hasColumn('customers', 'is_tipe_2')) {
            Schema::table('customers', fn (Blueprint $t) => $t->boolean('is_tipe_2')->default(false)->after('isSpecial'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_categories', 'diskon_tipe_2')) {
            Schema::table('product_categories', fn (Blueprint $t) => $t->dropColumn('diskon_tipe_2'));
        }
        if (Schema::hasColumn('customers', 'is_tipe_2')) {
            Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('is_tipe_2'));
        }
    }
};

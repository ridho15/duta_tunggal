<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Harga khusus "Tipe 3" (Rey 29 Des 2026): sama seperti Tipe 2, dengan diskon % kategori sendiri.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_categories', 'diskon_tipe_3')) {
            Schema::table('product_categories', fn (Blueprint $t) => $t->decimal('diskon_tipe_3', 5, 2)->default(0)->after('diskon_tipe_2'));
        }
        if (! Schema::hasColumn('customers', 'is_tipe_3')) {
            Schema::table('customers', fn (Blueprint $t) => $t->boolean('is_tipe_3')->default(false)->after('is_tipe_2'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_categories', 'diskon_tipe_3')) {
            Schema::table('product_categories', fn (Blueprint $t) => $t->dropColumn('diskon_tipe_3'));
        }
        if (Schema::hasColumn('customers', 'is_tipe_3')) {
            Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('is_tipe_3'));
        }
    }
};

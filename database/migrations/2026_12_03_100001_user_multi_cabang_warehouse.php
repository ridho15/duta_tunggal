<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User bisa ditugaskan ke lebih dari satu cabang / gudang (bukan semua).
 * users.cabang_id / users.warehouse_id tetap = cabang/gudang UTAMA (default dokumen baru);
 * tabel ini menyimpan cabang/gudang TAMBAHAN.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cabang_user')) {
            Schema::create('cabang_user', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('cabang_id');
                $table->primary(['user_id', 'cabang_id']);
                $table->index('cabang_id');
            });
        }

        if (! Schema::hasTable('user_warehouse')) {
            Schema::create('user_warehouse', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('warehouse_id');
                $table->primary(['user_id', 'warehouse_id']);
                $table->index('warehouse_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_warehouse');
        Schema::dropIfExists('cabang_user');
    }
};

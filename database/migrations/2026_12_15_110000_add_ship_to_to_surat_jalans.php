<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alamat kirim diisi saat membuat Surat Jalan (Ko Handy 15 Des 2026): di fase SO cara & alamat kirim belum final.
 * Kosong = memakai alamat kirim SO / alamat customer seperti sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surat_jalans', function (Blueprint $table) {
            if (! Schema::hasColumn('surat_jalans', 'ship_to_address')) {
                $table->text('ship_to_address')->nullable();
            }
            if (! Schema::hasColumn('surat_jalans', 'ship_to_recipient')) {
                $table->string('ship_to_recipient', 150)->nullable();
            }
            if (! Schema::hasColumn('surat_jalans', 'ship_to_phone')) {
                $table->string('ship_to_phone', 50)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('surat_jalans', function (Blueprint $table) {
            $table->dropColumn(['ship_to_address', 'ship_to_recipient', 'ship_to_phone']);
        });
    }
};

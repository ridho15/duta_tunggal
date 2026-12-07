<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email, fax dan telepon kantor customer boleh kosong di form (validasi nullable), tetapi kolomnya NOT NULL, sehingga
 * customer tanpa email (termasuk hasil migrasi V1) gagal disimpan saat diedit, misalnya waktu mengisi limit kredit.
 */
return new class extends Migration
{
    private const COLUMNS = ['email', 'fax', 'telephone'];

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                if (Schema::hasColumn('customers', $column)) {
                    $table->string($column)->nullable()->change();
                }
            }
        });
    }

    public function down(): void
    {
        // Tidak dikembalikan ke NOT NULL: data customer tanpa email yang sudah tersimpan akan membuat rollback gagal.
    }
};

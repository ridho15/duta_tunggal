<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan laba rugi, Ringkasan Bisnis dan Beranda menjumlah jurnal per akun dalam rentang tanggal. Tanpa indeks
 * (coa_id, date) setiap jumlah membaca seluruh tabel jurnal, yang lambat setelah data V1 masuk.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('journal_entries', 'journal_entries_coa_id_date_index')) {
            Schema::table('journal_entries', fn (Blueprint $t) => $t->index(['coa_id', 'date'], 'journal_entries_coa_id_date_index'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('journal_entries', 'journal_entries_coa_id_date_index')) {
            Schema::table('journal_entries', fn (Blueprint $t) => $t->dropIndex('journal_entries_coa_id_date_index'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tempo di luar Master Customer yang sudah disetujui lewat Penawaran (Ko Handy 29 Des 2026). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'tempo_khusus')) {
            Schema::table('quotations', fn (Blueprint $table) => $table->boolean('tempo_khusus')->default(false)->after('tempo_pembayaran')
                ->comment('Tempo berbeda dari master customer dan disetujui; dipakai SO & faktur'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'tempo_khusus')) {
            Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn('tempo_khusus'));
        }
    }
};

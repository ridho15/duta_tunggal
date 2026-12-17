<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Alasan penawaran disetujui otomatis oleh sistem (Ko Handy 17 Des 2026). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('quotations', 'auto_approved_reason')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->string('auto_approved_reason', 255)->nullable()->after('approve_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('quotations', 'auto_approved_reason')) {
            Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn('auto_approved_reason'));
        }
    }
};

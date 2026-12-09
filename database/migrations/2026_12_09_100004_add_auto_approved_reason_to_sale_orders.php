<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Alasan SO disetujui otomatis (tanpa penyetuju manusia); null = disetujui manual. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_orders', 'auto_approved_reason')) {
            Schema::table('sale_orders', function (Blueprint $table) {
                $table->string('auto_approved_reason', 255)->nullable()->after('approve_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sale_orders', 'auto_approved_reason')) {
            Schema::table('sale_orders', function (Blueprint $table) {
                $table->dropColumn('auto_approved_reason');
            });
        }
    }
};

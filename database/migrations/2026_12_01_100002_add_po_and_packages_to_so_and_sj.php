<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Format Surat Jalan Ko Handy (Des 2026): No. PO Customer (diisi di SO) dan jumlah paket / koli + rinciannya
 * (diisi saat membuat Surat Jalan) tercetak di Surat Jalan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_orders', 'customer_po_number')) {
                $table->string('customer_po_number', 100)->nullable()->after('so_number');
            }
        });
        Schema::table('surat_jalans', function (Blueprint $table) {
            if (! Schema::hasColumn('surat_jalans', 'package_count')) {
                $table->unsignedSmallInteger('package_count')->nullable()->after('delivery_date');
            }
            if (! Schema::hasColumn('surat_jalans', 'package_note')) {
                $table->string('package_note', 150)->nullable()->after('package_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sale_orders', fn (Blueprint $t) => $t->dropColumn('customer_po_number'));
        Schema::table('surat_jalans', fn (Blueprint $t) => $t->dropColumn(['package_count', 'package_note']));
    }
};

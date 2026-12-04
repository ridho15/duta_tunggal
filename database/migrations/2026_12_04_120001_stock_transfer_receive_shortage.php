<?php

use App\Support\Access;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Mutasi: terima dengan qty berbeda (4 Des 2026). Gudang tujuan mengisi "Qty diterima" per barang; kekurangan tetap di
 * gudang transit sampai diputuskan: dikembalikan ke gudang asal, atau dicatat sebagai kerugian (beban cabang pengirim).
 *
 *  - stock_transfer_shipment_items: received_quantity (null = pengiriman lama / belum diterima),
 *    shortage_resolution ('return' | 'loss'), shortage_resolved_at/_by, shortage_note.
 *  - stock_transfer_shipments.receive_note: alasan selisih saat terima.
 *  - Centang baru "Putuskan Selisih Terima" (gudang.transfer.resolve) diberikan ke peran yang punya "Tutup Sisa".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_shipment_items', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_transfer_shipment_items', 'received_quantity')) {
                $table->decimal('received_quantity', 18, 2)->nullable();
                $table->string('shortage_resolution', 10)->nullable();
                $table->timestamp('shortage_resolved_at')->nullable();
                $table->unsignedBigInteger('shortage_resolved_by')->nullable();
                $table->string('shortage_note', 500)->nullable();
            }
        });

        Schema::table('stock_transfer_shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_transfer_shipments', 'receive_note')) {
                $table->string('receive_note', 500)->nullable();
            }
        });

        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;   // peran tanpa checklist tersimpan memakai akses bawaan (sudah termasuk centang baru)
            }
            $current = AccessManager::roleKeys($role);
            if (in_array('gudang.transfer.close', $current, true) && ! in_array('gudang.transfer.resolve', $current, true)) {
                AccessManager::saveRoleKeys($role, [...$current, 'gudang.transfer.resolve'], 'update',
                    'Fitur baru: Putuskan Selisih Terima mutasi (mengikuti centang Tutup Sisa)');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::table('stock_transfer_shipment_items', function (Blueprint $table) {
            if (Schema::hasColumn('stock_transfer_shipment_items', 'received_quantity')) {
                $table->dropColumn(['received_quantity', 'shortage_resolution', 'shortage_resolved_at', 'shortage_resolved_by', 'shortage_note']);
            }
        });
        Schema::table('stock_transfer_shipments', function (Blueprint $table) {
            if (Schema::hasColumn('stock_transfer_shipments', 'receive_note')) {
                $table->dropColumn('receive_note');
            }
        });
    }
};

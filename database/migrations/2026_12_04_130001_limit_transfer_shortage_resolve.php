<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Keputusan Ko Handy 4 Des 2026: "Putuskan Selisih Terima" mutasi hanya Owner / Super Admin / Inventory Manager
 * (+ peran duplikatnya). Centang dicabut dari peran lain
 * (tercatat di riwayat akses); akses khusus user tetap dijaga controller (StockTransferController::mayResolveShortage).
 */
return new class extends Migration
{
    private const KEY = 'gudang.transfer.resolve';

    public function up(): void
    {
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists() || AccessDefaults::roleMayHold($role, self::KEY)) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (in_array(self::KEY, $current, true)) {
                AccessManager::saveRoleKeys($role, array_values(array_diff($current, [self::KEY])), 'update',
                    'Keputusan Ko Handy: Putuskan Selisih Terima hanya Owner / Inventory Manager');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        // Tidak dikembalikan: centang bisa diberikan ulang lewat halaman Peran & Hak Akses (peran yang diizinkan).
    }
};

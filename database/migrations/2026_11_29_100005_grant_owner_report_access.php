<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Laporan Gambaran Usaha (29 Nov 2026): peran yang checklist-nya tersimpan dan bisa membuka Laporan Keuangan
 * otomatis mendapat Ringkasan Bisnis, Laba per Produk & Customer, dan Modal Tertahan di Stok.
 */
return new class extends Migration
{
    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        $keys = ['laporan.ringkasan-bisnis.view', 'laporan.laba-produk-customer.view', 'laporan.stok-lambat.view'];
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! in_array('laporan.financial.view', $current, true)) {
                continue;
            }
            $add = array_values(array_diff($keys, $current));
            if ($add !== []) {
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Laporan Gambaran Usaha');
            }
        }
        Access::flush();
    }

    public function down(): void {}
};

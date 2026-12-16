<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Keputusan Ko Handy 16 Des 2026: Finance Manager & Akunting (dan peran hasil duplikatnya) mendapat centang
 * "Export / Import Excel" serta "Laporan Penjualan > Lihat HPP & Margin". Peran lain tidak diubah.
 */
return new class extends Migration
{
    private const KEYS = ['data.transfer.export', 'data.transfer.import', 'penjualan.laporan.margin'];

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;   // peran tanpa checklist memakai bawaan AccessDefaults
            }
            foreach (self::KEYS as $key) {
                if (AccessDefaults::defaultFor($role, $key) && ! in_array($role->name, config('access.super_roles', []), true)) {
                    $role->givePermissionTo(Access::PREFIX . $key);
                }
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        foreach (['data.transfer.export', 'data.transfer.import'] as $key) {
            \Spatie\Permission\Models\Permission::query()->where('name', Access::PREFIX . $key)->delete();
        }
        Access::flush();
    }
};

<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Centang baru "Laporan Penjualan > Lihat HPP & Margin" (keputusan Ko Handy 15 Des 2026).
 * Peran yang checklist-nya sudah diatur hanya mendapat centang ini bila termasuk akunting
 * (config access.action_default_roles); peran lain tidak lagi melihat HPP/margin sampai dicentang manual.
 */
return new class extends Migration
{
    private const KEY = 'penjualan.laporan.margin';

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            $configured = $role->permissions()->where('name', Access::CONFIGURED)->exists();
            if ($configured && AccessDefaults::defaultFor($role, self::KEY)) {
                $role->givePermissionTo(Access::PREFIX . self::KEY);
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        \Spatie\Permission\Models\Permission::query()->where('name', Access::PREFIX . self::KEY)->delete();
        Access::flush();
    }
};

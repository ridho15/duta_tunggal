<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Centang baru "Pesanan Penjualan (SO) > Bypass SO" (Ko Handy 16 Des 2026). Sebelumnya wewenang ini terkunci untuk
 * Super Admin / Owner / Finance Manager. Peran yang checklist-nya sudah diatur hanya mendapat centang ini bila
 * termasuk config access.action_default_roles (Finance Manager), supaya perilaku lama tetap sama sampai Owner mengubahnya.
 */
return new class extends Migration
{
    private const KEY = 'penjualan.so.credit-override';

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

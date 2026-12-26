<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Centang baru "Invoice Penjualan > Batalkan Faktur": route, tombol, dan service pembatalan memakai aturan yang sama.
 * Peran yang checklist-nya sudah diatur mendapat centang ini bila termasuk bawaan (Finance Manager, Owner, Super Admin),
 * sehingga yang dulu boleh membatalkan tetap boleh.
 */
return new class extends Migration
{
    private const KEY = 'penjualan.invoices.cancel';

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

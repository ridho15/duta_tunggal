<?php

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Database\Migrations\Migration;

/**
 * Leveling approval penawaran (Ko Handy, 14 Des 2026): penawaran dengan harga di bawah harga batas hanya boleh
 * di-approve Owner/Super Admin atau penyetuju yang ditunjuk. Izin baru "approve below-floor quotation" menandai
 * penyetuju yang ditunjuk itu; Owner/Super Admin tetap lolos lewat MenuAccess::isSuper tanpa izin ini.
 *
 * Owner & Super Admin diberi izin ini juga agar muncul tercentang di Peran & Hak Akses (konsisten dengan tampilan).
 * Sales Manager TIDAK diberi, sehingga hanya bisa menyetujui penawaran harga normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'approve below-floor quotation', 'guard_name' => 'web'],
            ['description' => 'Menyetujui quotation dengan harga di bawah harga batas'],
        );

        foreach (['Owner', 'Super Admin'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role && ! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }

        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permission = Permission::where('name', 'approve below-floor quotation')->where('guard_name', 'web')->first();
        if ($permission) {
            $permission->delete();
        }

        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

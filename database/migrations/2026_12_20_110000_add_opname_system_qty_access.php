<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

// Lihat stok sistem saat hitung opname (Ko Handy 20 Des 2026): bawaan hanya Owner/Super Admin, peran lain dicentang manual
return new class extends Migration
{
    private const KEYS = ['gudang.opname.system-qty'];

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            foreach (self::KEYS as $key) {
                if (AccessDefaults::defaultFor($role, $key)) {
                    $role->givePermissionTo(Access::PREFIX . $key);
                }
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        \Spatie\Permission\Models\Permission::query()->whereIn('name', array_map(fn ($k) => Access::PREFIX . $k, self::KEYS))->delete();
        Access::flush();
    }
};

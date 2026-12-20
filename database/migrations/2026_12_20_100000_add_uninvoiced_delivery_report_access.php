<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

// Laporan Surat Jalan Belum Diinvoice (Ko Handy 19 Des 2026): bawaan peran yang bisa membuka Laporan Keuangan
return new class extends Migration
{
    private const KEYS = ['laporan.sj-belum-invoice.view'];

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

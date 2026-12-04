<?php

use App\Support\Access;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Bug 4 Des 2026 (tester peran "Sales Umum"): centang Siapkan & Kirim (Lihat, Cek / Ubah Qty, Retur DO) tampil aktif, tetapi
 * KirimanController masih memakai aturan lama (peran gudang / Owner) sehingga peran lain ditolak 403. Mulai sekarang centang
 * yang disimpan Owner benar-benar berlaku (Access::explicitlyGranted).
 *
 * Data (keputusan Rey, opsi 1, pola sama dengan 2026_12_04_100001): peran yang dulu SUDAH bisa tidak berubah; peran yang
 * tercentang tetapi dulu tidak bisa, centangnya dicabut (tercatat) agar tidak tiba-tiba bisa masuk modul gudang. Owner
 * mencentang ulang untuk peran yang memang boleh (mis. Sales Umum).
 */
return new class extends Migration
{
    private const KEYS = ['gudang.kiriman.view', 'gudang.kiriman.process', 'gudang.kiriman.retur'];
    private const LEGACY_ROLES = ['Owner', 'Admin Inventory', 'Inventory Manager', 'Warehouse Staff', 'Checker', 'Checker Gudang'];

    public function up(): void
    {
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            $held = array_values(array_intersect(self::KEYS, $current));
            if ($held === [] || $this->couldAlreadyUse($role)) {
                continue;
            }
            AccessManager::saveRoleKeys($role, array_values(array_diff($current, self::KEYS)), 'update',
                'Perbaikan: centang Siapkan & Kirim (Lihat / Cek / Retur DO) dicabut, dulu tidak berfungsi untuk peran ini; centang ulang bila peran ini boleh');
        }
        Access::flush();
    }

    /** Aturan lama KirimanController: menu hp_kiriman (kode OWN/GDG, atau peran di luar peta) + peran gudang / izin DO. */
    private function couldAlreadyUse(Role $role): bool
    {
        $names = array_values(array_filter([$role->name, $role->base_role]));
        if (array_intersect($names, config('access.super_roles', [])) !== []) {
            return true;
        }
        $codes = [];
        foreach ((array) config('menu_access.role_groups', []) as $code => $roles) {
            if (array_intersect($names, (array) $roles)) {
                $codes[] = $code;
            }
        }
        $menuOk = $codes === [] || array_intersect($codes, (array) config('menu_access.menus.hp_kiriman', [])) !== [];
        $roleOk = array_intersect($names, self::LEGACY_ROLES) !== []
            || $role->permissions()->whereIn('name', ['check delivery order', 'update delivery order'])->exists();

        return $menuOk && $roleOk;
    }

    public function down(): void
    {
        // Tidak dikembalikan: centang dapat diberikan ulang lewat Peran & Hak Akses.
    }
};

<?php

use App\Support\Access;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Bug 4 Des 2026: centang "Konfirmasi Stok DO" (Siapkan & Kirim) dan "Kirim" (Perintah Kirim DO) tampil aktif, tetapi
 * server masih memakai aturan lama (peran Super Admin/Owner/Admin/Checker atau izin 'response delivery order') sehingga
 * peran lain ditolak 403. Mulai sekarang centang tersebut memberi izin lama itu (config/access.php).
 *
 * Data (keputusan Rey 4 Des 2026, pilihan 1): peran yang dulu SUDAH bisa tidak berubah; peran gudang yang tercentang
 * diberi izin; peran non-gudang yang tercentang tetapi dulu tidak bisa, centangnya dicabut (bisa dicentang ulang).
 */
return new class extends Migration
{
    private const KEYS = ['gudang.kiriman.confirm', 'penjualan.do.send'];
    private const ALREADY = ['Super Admin', 'Owner', 'Admin', 'Checker'];
    private const WAREHOUSE = ['Checker', 'Warehouse Staff', 'Admin Inventory', 'Inventory Manager'];

    public function up(): void
    {
        Permission::firstOrCreate(['name' => 'response delivery order', 'guard_name' => 'web']);

        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (array_intersect(self::KEYS, $current) === []) {
                continue;
            }
            $names = array_filter([$role->name, $role->base_role]);
            if (array_intersect($names, self::ALREADY) !== [] || $role->hasPermissionTo('response delivery order')) {
                continue;   // sudah bisa sebelum perbaikan
            }
            if (array_intersect($names, self::WAREHOUSE) !== []) {
                // simpan ulang: izin lama yang dipetakan ke centang ikut diberikan
                AccessManager::saveRoleKeys($role, $current, 'update', 'Perbaikan: Konfirmasi Stok DO / Kirim DO kini berfungsi');
            } else {
                AccessManager::saveRoleKeys($role, array_values(array_diff($current, self::KEYS)), 'update',
                    'Perbaikan: centang Konfirmasi Stok DO / Kirim DO dicabut (dulu tidak berfungsi untuk peran ini)');
            }
        }

        // Akses khusus user yang menambah centang ini: beri izin lama juga.
        $userIds = \Illuminate\Support\Facades\DB::table('model_has_permissions as mp')
            ->join('permissions as p', 'p.id', '=', 'mp.permission_id')
            ->where('mp.model_type', \App\Models\User::class)
            ->whereIn('p.name', array_map(fn ($k) => Access::PREFIX . $k, self::KEYS))
            ->distinct()->pluck('mp.model_id');
        foreach (\App\Models\User::query()->whereIn('id', $userIds)->get() as $user) {
            $user->givePermissionTo('response delivery order');
        }

        Access::flush();
    }

    public function down(): void {}
};

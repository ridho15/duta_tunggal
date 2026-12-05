<?php

/**
 * Bug 5 Des 2026 (peran "Admin Inventory Umum", duplikat Admin Inventory): centang "Pesanan Pembelian (PO): Lihat" aktif
 * tetapi PO ditolak 403 karena aturan lama harga PO (hanya Owner / Purchasing / Finance / Inventory Manager).
 * Centang yang disimpan Owner sekarang berlaku; staf gudang tanpa centang tetap tidak bisa membuka PO.
 */

use App\Models\User;
use App\Support\Access;
use App\Support\AccessManager;
use Spatie\Permission\Models\Role;

function poTickUser(string $name, array $keys, ?string $base = null): User
{
    $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    if ($base) {
        $role->forceFill(['base_role' => $base])->save();
    }
    AccessManager::saveRoleKeys($role, $keys);
    $user = User::factory()->create(['manage_type' => ['all']]);
    $user->assignRole($role);
    Access::flush();

    return $user;
}

it('peran gudang dengan centang PO Lihat bisa membuka daftar PO', function () {
    Role::firstOrCreate(['name' => 'Admin Inventory', 'guard_name' => 'web']);
    $user = poTickUser('Admin Inventory Umum', ['pembelian.po.view', 'pembelian.po.print'], 'Admin Inventory');

    $this->actingAs($user)->get(route('pembelian.po.index'))->assertOk();
});

it('peran gudang tanpa centang PO Lihat tetap ditolak', function () {
    $user = poTickUser('Warehouse Staff', ['gudang.penerimaan.view']);

    $this->actingAs($user)->get(route('pembelian.po.index'))->assertForbidden();
});

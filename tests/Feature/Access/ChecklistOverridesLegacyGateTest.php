<?php

use App\Models\User;
use App\Support\Access;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// 21 Des 2026: centang Owner di Peran & Hak Akses harus berlaku walau peran tidak ada di daftar lama controller
// (Fadhlan/Sales Manager ditolak "Tidak punya akses" padahal sudah dicentang).

function legacyGateUser(string $roleName, array $keys): User
{
    $ctx = stkContext();
    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    foreach (array_merge([Access::CONFIGURED], array_map(fn ($k) => Access::PREFIX . $k, $keys)) as $perm) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => ['all']]);
    $user->assignRole($role);
    Access::flush();

    return $user;
}

it('peran di luar daftar lama yang dicentang bisa membuka Master Produk dan Master Customer', function () {
    $user = legacyGateUser('Admin Gudang Uji', ['master.products.view', 'master.customers.view']);

    $this->actingAs($user)->get(route('master.products.index'))->assertOk();
    $this->get(route('master.customers.index'))->assertOk();
});

it('tanpa centang halaman itu tetap ditolak', function () {
    $user = legacyGateUser('Admin Gudang Uji 2', ['master.customers.view']);

    $this->actingAs($user)->get(route('master.products.index'))->assertForbidden();
});

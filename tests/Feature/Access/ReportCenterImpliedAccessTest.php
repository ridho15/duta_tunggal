<?php

/**
 * Peran yang mencentang laporan di Pusat Laporan (mis. Stok Barang Terjual, Cetak Banyak Produk) tanpa mencentang
 * "Pusat Laporan > Lihat" tetap bisa membuka Pusat Laporan; isinya hanya laporan yang dicentang (15 Des 2026).
 */

use App\Models\User;
use App\Support\Access;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function rcRole(string $name, array $keys): Role
{
    $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    foreach (array_merge([Access::CONFIGURED], array_map(fn ($k) => Access::PREFIX . $k, $keys)) as $perm) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }

    return $role;
}

it('laporan yang dicentang bisa dijangkau walau Pusat Laporan > Lihat tidak dicentang', function () {
    $ctx = stkContext();
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => []]);
    $user->assignRole(rcRole('Admin Inventory V2 2', ['laporan.stok-terjual.view', 'laporan.cetak-produk.view']));
    Access::flush();

    $this->actingAs($user)->get(route('laporan.pusat.index'))->assertOk()
        ->assertSee('Stok Barang Terjual')->assertSee('Cetak Banyak Produk')
        ->assertDontSee('Detail Pembelian');
    $this->get(route('laporan.stok-terjual.index'))->assertOk();
    $this->get(route('laporan.cetak-produk.index'))->assertOk();
    $this->get(route('dashboard'))->assertSee(route('laporan.pusat.index'), false); // link menu tampil
});

it('peran tanpa satu pun laporan tetap tidak bisa membuka Pusat Laporan', function () {
    $ctx = stkContext();
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => []]);
    $user->assignRole(rcRole('Staf Tanpa Laporan', ['penjualan.so.view']));
    Access::flush();

    expect(Access::allowsRoute('laporan.pusat.index', $user))->toBeFalse();
});

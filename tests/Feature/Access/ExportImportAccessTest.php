<?php

use App\Models\User;
use App\Support\Access;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// Keputusan Ko Handy 16 Des 2026: export & import Excel lewat centang di Peran & Hak Akses,
// bawaan Finance Manager & Accounting; tetap hanya untuk halaman yang boleh dibuka peran itu.

function xiUser(string $roleName, array $keys): User
{
    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    foreach (array_merge([Access::CONFIGURED], array_map(fn ($k) => Access::PREFIX . $k, $keys)) as $perm) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }
    $ctx = stkContext();
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => []]);
    $user->assignRole($role);
    Access::flush();

    return $user;
}

it('tanpa centang Export, Excel piutang & giro ditolak dan tombolnya tidak tampil', function () {
    $user = xiUser('Kasir Uji XI', ['penjualan.piutang.view', 'penjualan.receipts.view']);

    $this->actingAs($user)->get(route('penjualan.piutang.excel'))->assertForbidden();
    $this->actingAs($user)->get(route('penjualan.receipts.giro.excel'))->assertForbidden();
    $this->actingAs($user)->get(route('penjualan.piutang.index'))->assertOk()->assertDontSee('Ekspor Excel');
    $this->actingAs($user)->get(route('penjualan.receipts.giro'))->assertOk()->assertDontSee('Ekspor Excel');
});

it('dengan centang Export, Excel piutang (saldo per tanggal) dan giro bisa diunduh', function () {
    $user = xiUser('Akunting Uji XI', ['penjualan.piutang.view', 'penjualan.receipts.view', 'data.transfer.export']);

    $this->actingAs($user)->get(route('penjualan.piutang.index'))->assertOk()->assertSee('Ekspor Excel');
    $res = $this->actingAs($user)->get(route('penjualan.piutang.excel'))->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('piutang-customer-per-' . now()->format('Y-m-d'));
    $this->actingAs($user)->get(route('penjualan.receipts.giro.excel', ['status' => 'all']))->assertOk();
});

it('centang Export tidak membuka Excel halaman yang tidak boleh dibuka', function () {
    $user = xiUser('Akunting Sempit XI', ['penjualan.receipts.view', 'data.transfer.export']);

    $this->actingAs($user)->get(route('penjualan.piutang.excel'))->assertForbidden();
});

it('bawaan export/import: Finance Manager & Accounting ya, Sales Manager tidak', function () {
    $role = fn (string $n) => Role::firstOrCreate(['name' => $n, 'guard_name' => 'web']);
    foreach (['Finance Manager', 'Accounting'] as $n) {
        expect(\App\Support\AccessDefaults::defaultFor($role($n), 'data.transfer.export'))->toBeTrue($n);
        expect(\App\Support\AccessDefaults::defaultFor($role($n), 'data.transfer.import'))->toBeTrue($n);
    }
    expect(\App\Support\AccessDefaults::defaultFor($role('Sales Manager'), 'data.transfer.export'))->toBeFalse();
});

<?php

/**
 * Ko Handy 16 Des 2026: setiap halaman punya Ekspor Excel. Halaman laporan yang sebelumnya hanya PDF / tanpa unduhan.
 */

use App\Exports\PageViewExport;
use App\Models\AccountingPeriod;
use App\Models\User;
use App\Support\Access;
use App\Support\DataTransfer;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    $this->owner = $this->ctx['user'];
    $this->owner->syncRoles([Role::findByName('Owner')]);
    Access::flush();
});

it('Owner bisa mengunduh Excel laporan keuangan, gambaran usaha dan antrean kiriman', function (string $route, array $params) {
    $res = $this->actingAs($this->owner)->get(route($route, $params));
    $res->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('.xlsx');
})->with([
    'neraca saldo' => ['laporan.financial.trial-balance.excel', []],
    'laba rugi' => ['laporan.financial.income-statement.excel', []],
    'neraca' => ['laporan.financial.balance-sheet.excel', []],
    'arus kas' => ['laporan.financial.cash-flow.excel', ['method' => 'indirect']],
    'ringkasan bisnis' => ['laporan.ringkasan-bisnis.excel', []],
    'laba per produk' => ['laporan.laba-produk-customer.excel', []],
    'laba per customer' => ['laporan.laba-produk-customer.excel', ['by' => 'customer']],
    'modal tertahan' => ['laporan.stok-lambat.excel', []],
    'penjualan terbesar' => ['laporan.stok-lambat.excel', ['kelompok' => 'top']],
    'kiriman' => ['gudang.kiriman.excel', ['tab' => 'terkirim']],
]);

it('tombol Ekspor Excel tampil di halaman laporan untuk Owner', function () {
    foreach (['laporan.financial.balance-sheet', 'laporan.financial.cash-flow', 'laporan.stok-lambat.index', 'gudang.kiriman.index'] as $route) {
        $this->actingAs($this->owner)->get(route($route))->assertOk()->assertSee('Ekspor Excel');
    }
    expect(DataTransfer::datasets())->toHaveKey('keuangan.period');
});

it('tanpa centang Export, Excel laporan ditolak dan tombolnya tidak tampil', function () {
    $role = Role::firstOrCreate(['name' => 'Gudang Uji Excel', 'guard_name' => 'web']);
    foreach ([Access::CONFIGURED, Access::PREFIX . 'gudang.kiriman.view'] as $perm) {
        $role->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }
    $user = User::factory()->create(['cabang_id' => $this->ctx['cabang']->id, 'manage_type' => ['all']]);
    $user->assignRole($role);
    Access::flush();

    $this->actingAs($user)->get(route('gudang.kiriman.excel'))->assertForbidden();
    $this->actingAs($user)->get(route('gudang.kiriman.index'))->assertOk()->assertDontSee('Ekspor Excel');
});

it('angka format Indonesia di Excel dari tampilan cetak menjadi angka, kode akun tetap teks', function () {
    expect(PageViewExport::toNumber('Rp 1.234.567,50'))->toBe(1234567.5)
        ->and(PageViewExport::toNumber('(2.000)'))->toBe(-2000.0)
        ->and(PageViewExport::toNumber('1120'))->toBeNull()
        ->and(PageViewExport::toNumber('000777'))->toBeNull();
});

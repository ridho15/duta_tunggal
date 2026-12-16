<?php

/** Laporan Bypass / Pengecualian (Ko Handy 16 Des 2026): siapa, kapan, dokumen apa, alasannya; hanya Owner kecuali dicentang. */

use App\Models\ApprovalOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function bypassRow(array $ctx, string $reason = 'Customer lama, pembayaran sedang diproses'): array
{
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'approved', 'total_amount' => 50000000]);
    $fm = ctlUser($ctx, 'Finance Manager');
    $fm->update(['name' => 'Dewi Finance']);
    ApprovalOverride::create([
        'document_type' => 'sale_order', 'document_id' => $so->id, 'user_id' => $fm->id, 'amount' => 50000000,
        'reason' => $reason, 'context' => ['kind' => 'credit_limit', 'document_number' => $so->so_number, 'blocked_by' => []],
    ]);

    return [$so, $fm];
}

it('Owner melihat siapa, kapan, SO, nilai, dan alasan bypass; bisa filter jenis dan unduh Excel', function () {
    $ctx = stkContext();
    [$so] = bypassRow($ctx);
    $owner = ctlUser($ctx, 'Owner');

    $this->actingAs($owner)->get(route('laporan.bypass.index'))->assertOk()
        ->assertSee('Dewi Finance')->assertSee($so->so_number)->assertSee('Bypass SO (lewat limit / lewat tempo)')
        ->assertSee('Customer lama, pembayaran sedang diproses')->assertSee('Rp 50.000.000');

    $this->actingAs($owner)->get(route('laporan.bypass.index', ['jenis' => 'self_approval']))->assertOk()
        ->assertSee('Tidak ada bypass pada periode dan filter ini');

    $this->actingAs($owner)->get(route('laporan.bypass.excel'))->assertOk()
        ->assertHeader('content-disposition');
});

it('hanya Owner bawaannya; peran lain (termasuk Finance Manager) ditolak sampai dicentang', function () {
    $ctx = stkContext();
    [, $fm] = bypassRow($ctx);

    $this->actingAs($fm)->get(route('laporan.bypass.index'))->assertForbidden();

    $role = \Spatie\Permission\Models\Role::findByName('Finance Manager', 'web');
    \App\Support\AccessDefaults::ensurePermissions();
    \App\Support\AccessDefaults::installFor($role);
    $role->givePermissionTo(\App\Support\Access::PREFIX . 'laporan.bypass.view');
    \App\Support\Access::flush();
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($fm->fresh())->get(route('laporan.bypass.index'))->assertOk()->assertSee('Dewi Finance');
});

it('detail SO menampilkan siapa yang bypass, jam, dan alasannya', function () {
    $ctx = stkContext();
    [$so] = bypassRow($ctx, 'Disetujui karena DP sudah masuk rekening');

    $this->actingAs(ctlUser($ctx, 'Owner'))->get(route('penjualan.so.show', $so->id))->assertOk()
        ->assertSee('Disetujui dengan pengecualian')->assertSee('Dewi Finance')
        ->assertSee('Alasan: Disetujui karena DP sudah masuk rekening')->assertSee('Lihat Laporan Bypass');
});

<?php

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/** Laporan 9 Des 2026: user yang dibatasi gudang bisa mengirim DO dari gudang yang tidak ditugaskan. */
it('user gudang terbatas tidak bisa cek / kirim / konfirmasi DO dari gudang lain; DO gudangnya sendiri tetap bisa dibuka', function () {
    $ctx = stkContext();
    $other = Warehouse::factory()->create(['cabang_id' => $ctx['cabang']->id, 'kode' => 'S0-3', 'name' => 'Gudang Lain', 'status' => 1]);

    $staff = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'warehouse_id' => $ctx['warehouse']->id, 'manage_type' => []]);
    $staff->assignRole(Role::findByName('Checker'));

    [$so, $soItem] = stkSaleOrder($ctx, 5);
    $foreign = stkDeliveryOrder($ctx, $so, $soItem, 2, 'approved', $other);
    $own = stkDeliveryOrder($ctx, $so, $soItem, 2, 'approved');

    $this->actingAs($staff)->get(route('gudang.kiriman.check', $foreign))
        ->assertRedirect(route('gudang.kiriman.index'))->assertSessionHas('error', fn ($m) => str_contains($m, 'S0-3'));
    $this->post(route('gudang.kiriman.submitCheck', $foreign), ['checked_items' => []])->assertSessionHas('error');
    $this->post(route('penjualan.do.send', $foreign))->assertSessionHas('error', fn ($m) => str_contains($m, 'bukan gudang tugas Anda'));
    $this->post(route('penjualan.do.confirmStock', $foreign))->assertSessionHas('error');
    expect($foreign->fresh()->status)->toBe('approved');

    $this->get(route('gudang.kiriman.check', $own))->assertOk();
});

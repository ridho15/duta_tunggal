<?php

/**
 * Keputusan Ko Handy #4: pembatalan SO/DO.
 *  - SO tanpa DO aktif hanya dibatalkan Manager/Super Admin.
 *  - DO: Sales MENGAJUKAN pembatalan; Gudang/Manager/Super Admin MENGHAPUS.
 */

use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\User;
use App\Support\MenuAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function cancelUser(array $ctx, string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $u->assignRole($role);
    MenuAccess::flush();

    return $u;
}

it('#4 SO: hanya Manager/Super Admin yang bisa membatalkan SO tanpa DO', function () {
    $ctx = stkContext();
    $so = SaleOrder::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'approved']);
    SaleOrderItem::factory()->create(['sale_order_id' => $so->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => null]);

    $sales = cancelUser($ctx, 'Sales');
    $this->actingAs($sales)->post(route('penjualan.so.cancel', $so), ['reason' => 'Coba batal'])->assertRedirect();
    expect($so->fresh()->status)->toBe('approved'); // ditolak, tidak berubah

    $manager = cancelUser($ctx, 'Sales Manager');
    $this->actingAs($manager)->post(route('penjualan.so.cancel', $so), ['reason' => 'Pelanggan membatalkan'])->assertRedirect();
    expect($so->fresh()->status)->toBe('canceled');
});

it('#4 DO: Sales mengajukan, Gudang menghapus; Sales tidak bisa menghapus', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');

    $sales = cancelUser($ctx, 'Sales');
    // Sales mengajukan pembatalan
    $this->actingAs($sales)->post(route('penjualan.do.request-cancel', $do), ['reason' => 'Pesanan berubah'])->assertRedirect();
    expect($do->fresh()->cancel_requested_at)->not->toBeNull()
        ->and($do->fresh()->status)->not->toBe('closed');

    // Sales TIDAK bisa menghapus/membatalkan
    $this->actingAs($sales)->post(route('penjualan.do.cancel', $do), ['reason' => 'Pesanan berubah'])->assertRedirect();
    expect($do->fresh()->status)->not->toBe('closed');

    // Gudang (Checker punya 'response delivery order') MENGHAPUS
    $gudang = cancelUser($ctx, 'Checker');
    $gudang->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'response delivery order', 'guard_name' => 'web']));
    MenuAccess::flush();
    $this->actingAs($gudang)->post(route('penjualan.do.cancel', $do), ['reason' => 'Disetujui gudang'])->assertRedirect();
    expect($do->fresh()->status)->toBe('closed');
});

it('Revisi SO: DO belum ber-SJ ikut dibatalkan, SO batal, form SO baru terisi salinannya', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');

    $sales = cancelUser($ctx, 'Sales');
    $this->actingAs($sales)->post(route('penjualan.so.revise', $so), ['reason' => 'Salah tipe barang'])->assertSessionHas('error');
    expect($so->fresh()->status)->not->toBe('canceled');

    $manager = cancelUser($ctx, 'Sales Manager');
    $this->actingAs($manager)->get(route('penjualan.so.show', $so))->assertOk()->assertSee('Revisi SO');
    $this->actingAs($manager)->post(route('penjualan.so.revise', $so), ['reason' => 'Salah tipe barang'])
        ->assertRedirect(route('penjualan.so.create', ['copy_from' => $so->id]))
        ->assertSessionHas('success', fn ($m) => str_contains($m, $do->do_number));

    expect($do->fresh()->status)->toBe('closed')
        ->and($so->fresh()->status)->toBe('canceled')
        ->and($so->fresh()->notes)->toContain('Dibatalkan untuk revisi')
        ->and((float) \App\Models\InventoryStock::where('product_id', $ctx['product']->id)->where('warehouse_id', $ctx['warehouse']->id)->value('qty_available'))->toBe(20.0);

    $this->actingAs($manager)->get(route('penjualan.so.create', ['copy_from' => $so->id]))
        ->assertOk()
        ->assertSee($ctx['customer']->name)
        ->assertSee($ctx['product']->name);
});

it('Revisi SO: form copy_from mengisi customer dan cabang asal walau pembuat tidak punya cabang tetap', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $so->update(['status' => 'canceled']);

    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $super = User::factory()->create(['cabang_id' => null, 'manage_type' => 'all']);
    $super->assignRole('Super Admin');
    MenuAccess::flush();

    $response = $this->actingAs($super)->get(route('penjualan.so.create', ['copy_from' => $so->id]))
        ->assertOk()
        ->assertSee($ctx['customer']->name)
        ->assertSee($ctx['product']->name);

    $customers = collect($response->viewData('customers'));
    expect($customers->pluck('id')->all())->toContain($ctx['customer']->id)
        ->and($response->getContent())->toContain("selected: '{$so->cabang_id}'");
});

it('Revisi SO saat strict_dispatch aktif membatalkan DO yang masih berstatus request_stock', function () {
    config(['sales.stock.strict_dispatch' => true]);
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'request_stock');

    $manager = cancelUser($ctx, 'Sales Manager');
    $this->actingAs($manager)->post(route('penjualan.so.revise', $so), ['reason' => 'Salah tipe barang'])
        ->assertRedirect(route('penjualan.so.create', ['copy_from' => $so->id]));

    expect($do->fresh()->status)->toBe('closed')
        ->and($so->fresh()->status)->toBe('canceled');
});

it('Revisi SO ditolak bila DO sudah ber-Surat Jalan, tidak ada yang berubah', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');
    $sj = \App\Models\SuratJalan::create(['sj_number' => 'SJ-REV-1', 'cabang_id' => $ctx['cabang']->id, 'status' => \App\Models\SuratJalan::STATUS_ISSUED, 'issued_at' => now()]);
    $sj->deliveryOrder()->attach($do->id);

    $manager = cancelUser($ctx, 'Sales Manager');
    $this->actingAs($manager)->post(route('penjualan.so.revise', $so), ['reason' => 'Salah tipe barang'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'sudah ber-Surat Jalan'));

    expect($do->fresh()->status)->toBe('approved')->and($so->fresh()->status)->toBe('approved');
});

it('DO yang sudah dikonfirmasi checker tidak bisa dibatalkan atau ikut Revisi SO, stok tidak kembali', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');
    \App\Models\DeliveryOrderItemCheck::create(['delivery_order_item_id' => $do->deliveryOrderItem()->value('id'), 'checked_by' => $ctx['user']->id, 'checked_at' => now()]);
    $do->update(['status' => 'confirmed']);
    $stockBefore = (float) \App\Models\InventoryStock::where('product_id', $ctx['product']->id)->where('warehouse_id', $ctx['warehouse']->id)->value('qty_available');

    $manager = cancelUser($ctx, 'Sales Manager');
    $this->actingAs($manager)->post(route('penjualan.do.cancel', $do), ['reason' => 'Coba batal'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'dikonfirmasi checker'));
    $this->actingAs($manager)->post(route('penjualan.so.revise', $so), ['reason' => 'Salah tipe barang'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'dikonfirmasi checker'));

    expect($do->fresh()->status)->toBe('confirmed')
        ->and($so->fresh()->status)->toBe('approved')
        ->and((float) \App\Models\InventoryStock::where('product_id', $ctx['product']->id)->where('warehouse_id', $ctx['warehouse']->id)->value('qty_available'))->toBe($stockBefore);
});

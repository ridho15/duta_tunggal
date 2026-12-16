<?php

/**
 * Ko Handy 16 Des 2026: selama stock opname gudang berjalan, DO & Surat Jalan dari gudang itu dikunci.
 */

use App\Models\DeliveryOrder;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\DeliveryOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function lockCtx(string $opnameStatus): array
{
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$so, $item] = stkSaleOrder($ctx, 20);
    $do = stkDeliveryOrder($ctx, $so, $item, 12);
    app(DeliveryOrderService::class)->createWarehouseConfirmationsForDeliveryOrder($do);
    $opname = StockOpname::create([
        'opname_number' => 'OPN-LOCK-' . uniqid(), 'opname_date' => now()->toDateString(),
        'warehouse_id' => $ctx['warehouse']->id, 'status' => $opnameStatus, 'created_by' => $ctx['user']->id,
    ]);
    $checker = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $checker->assignRole(Role::firstOrCreate(['name' => 'Checker', 'guard_name' => 'web']));

    return [$ctx, $do, $opname, $checker];
}

it('menolak konfirmasi stok DO dan pembuatan Surat Jalan dari gudang yang sedang dihitung', function () {
    [$ctx, $do, $opname, $checker] = lockCtx('in_progress');

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('error');
    expect(session('error'))->toContain('sedang stock opname')->toContain($opname->opname_number);
    expect($do->fresh()->status)->toBe('request_stock');

    $this->actingAs($ctx['user'])->post(route('penjualan.sj.store'), ['delivery_order_ids' => [$do->id]])
        ->assertSessionHas('error');
    expect(session('error'))->toContain('sedang stock opname');
});

it('opname Selesai tapi belum disetujui tetap mengunci', function () {
    [, $do, , $checker] = lockCtx('completed');

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('error');
    expect(session('error'))->toContain('sedang stock opname');
});

it('opname yang sudah disetujui, draft, atau dibatalkan tidak mengunci', function (string $status) {
    [, $do, , $checker] = lockCtx($status);

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('success');
    expect($do->fresh()->status)->toBe('approved');
})->with(['approved', 'draft', 'cancelled']);

it('opname gudang lain tidak mengunci DO gudang ini', function () {
    [$ctx, $do, $opname, $checker] = lockCtx('in_progress');
    $opname->update(['warehouse_id' => stkWarehouse($ctx, 'Gudang Lain')->id]);

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('success');
});

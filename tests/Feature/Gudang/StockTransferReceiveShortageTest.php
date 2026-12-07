<?php

/**
 * Mutasi: terima dengan qty berbeda (4 Des 2026). Gudang tujuan mengisi "Qty diterima"; kekurangan tetap di gudang transit
 * sampai diputuskan: dikembalikan ke gudang asal, atau dicatat kerugian cabang pengirim (Dr HPP / Cr Persediaan).
 * Mutasi baru Selesai setelah semua selisih diputuskan.
 */

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

function rsTransfer(array $ctx, $to, float $qty): array
{
    $st = StockTransfer::create(['transfer_number' => 'ST-RS-'.uniqid(), 'from_warehouse_id' => $ctx['warehouse']->id, 'to_warehouse_id' => $to->id,
        'transfer_date' => now()->toDateString(), 'status' => 'Draft']);
    $item = StockTransferItem::create(['stock_transfer_id' => $st->id, 'product_id' => $ctx['product']->id, 'quantity' => $qty,
        'from_warehouse_id' => $ctx['warehouse']->id, 'to_warehouse_id' => $to->id]);
    $svc = app(StockTransferService::class);
    $svc->requestTransfer($st->fresh());
    $svc->approveStockTransfer($st->fresh());

    return [$st, $item, $svc->shipTransfer($st->fresh(), [$item->id => $qty])];
}

function rsNet(StockTransfer $st, string $code, int $cabangId): float
{
    $coaId = ChartOfAccount::where('code', $code)->value('id');

    return round((float) JournalEntry::withoutGlobalScopes()->where('source_type', StockTransfer::class)->where('source_id', $st->id)
        ->where('coa_id', $coaId)->where('cabang_id', $cabangId)->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) n')->value('n'), 2);
}

beforeEach(function () {
    $this->ctx = stkContext();
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 120);
    $this->tujuan = stkWarehouse($this->ctx, 'Gudang Tujuan');
    $this->svc = app(StockTransferService::class);
});

it('dikirim 100 diterima 95: tujuan +95, 5 tetap di transit, mutasi belum Selesai; dikembalikan → asal +5, Selesai', function () {
    [$st, , $shipment] = rsTransfer($this->ctx, $this->tujuan, 100);
    $line = $shipment->items->first();

    $this->svc->receiveShipment($shipment, null, [$line->id => 95], '5 dus tertinggal di gudang asal');

    $transit = $this->svc->transitWarehouse($this->tujuan->cabang_id);
    expect(stkStock($this->ctx['product'], $this->tujuan)['available'])->toBe(95.0)
        ->and(stkStock($this->ctx['product'], $transit)['available'])->toBe(5.0)
        ->and($line->fresh()->hasPendingShortage())->toBeTrue()
        ->and($shipment->fresh()->receive_note)->toBe('5 dus tertinggal di gudang asal')
        ->and($st->fresh()->status)->toBe('Shipped');

    $this->svc->resolveShortage($line->fresh(), 'return', 'Ternyata tidak ikut naik kendaraan');

    expect(stkStock($this->ctx['product'], $this->ctx['warehouse'])['available'])->toBe(25.0)   // 120 − 100 + 5
        ->and(stkStock($this->ctx['product'], $transit)['available'])->toBe(0.0)
        ->and($line->fresh()->shortage_resolution)->toBe('return')
        ->and($st->fresh()->status)->toBe('Completed');

    // mutasi satu cabang: tanpa jurnal
    expect(JournalEntry::withoutGlobalScopes()->where('source_type', StockTransfer::class)->where('source_id', $st->id)->count())->toBe(0);
});

it('antar cabang, dikirim 5 diterima 3, 2 dicatat kerugian: beban HPP cabang pengirim, persediaan pindah hanya 3', function () {
    $cabangB = Cabang::factory()->create(['kode' => 'RS-'.uniqid(), 'nama' => 'Cabang B', 'status' => 1]);
    $gudangB = stkWarehouse($this->ctx, 'Gudang Cabang B', $cabangB);
    [$st, , $shipment] = rsTransfer($this->ctx, $gudangB, 5);   // HPP 5.000
    $line = $shipment->items->first();

    $this->svc->receiveShipment($shipment, null, [$line->id => 3], '2 pcs pecah di jalan');
    $this->svc->resolveShortage($line->fresh(), 'loss', 'Pecah, tidak bisa diklaim');

    $a = $this->ctx['cabang']->id;
    $b = $cabangB->id;
    expect(rsNet($st, '1140.10', $a))->toBe(-25000.0)    // keluar 5 dari gudang asal
        ->and(rsNet($st, '5100.10', $a))->toBe(10000.0)  // kerugian 2 × 5.000
        ->and(rsNet($st, '1180.02', $a))->toBe(15000.0)
        ->and(rsNet($st, '1140.10', $b))->toBe(15000.0)  // yang benar-benar diterima 3
        ->and(rsNet($st, '1180.02', $b))->toBe(-15000.0)
        ->and(stkStock($this->ctx['product'], $gudangB)['available'])->toBe(3.0)
        ->and(stkStock($this->ctx['product'], $this->svc->transitWarehouse($b))['available'])->toBe(0.0)
        ->and($st->fresh()->status)->toBe('Completed');
});

it('qty diterima melebihi qty dikirim atau selisih tanpa alasan ditolak dengan solusi, tidak ada stok bergerak', function () {
    [, , $shipment] = rsTransfer($this->ctx, $this->tujuan, 10);
    $line = $shipment->items->first();

    expect(fn () => $this->svc->receiveShipment($shipment, null, [$line->id => 11], 'lebih'))
        ->toThrow(ValidationException::class, 'harus antara 0 dan qty dikirim');
    expect(fn () => $this->svc->receiveShipment($shipment, null, [$line->id => 8], ''))
        ->toThrow(ValidationException::class, 'isi alasan selisih');
    expect(stkStock($this->ctx['product'], $this->tujuan)['available'])->toBe(0.0)
        ->and($shipment->fresh()->received_at)->toBeNull();
});

it('selisih yang sudah diputuskan tidak bisa diputuskan lagi', function () {
    [, , $shipment] = rsTransfer($this->ctx, $this->tujuan, 10);
    $line = $shipment->items->first();
    $this->svc->receiveShipment($shipment, null, [$line->id => 9], 'Satu rusak');
    $this->svc->resolveShortage($line->fresh(), 'loss', 'Rusak total');

    expect(fn () => $this->svc->resolveShortage($line->fresh(), 'return', 'Coba lagi'))
        ->toThrow(ValidationException::class, 'sudah diputuskan');
});

it('lewat halaman: terima dengan qty diterima lalu putuskan selisih', function () {
    $user = User::factory()->create(['cabang_id' => $this->ctx['cabang']->id]);
    $user->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
    [$st, , $shipment] = rsTransfer($this->ctx, $this->tujuan, 10);
    $line = $shipment->items->first();

    $this->actingAs($user)
        ->post(route('gudang.transfer.receive', $shipment), ['received' => [$line->id => 7], 'receive_note' => '3 belum dimuat'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'diterima dengan selisih'));
    expect($line->fresh()->transferItem->receivedQuantity())->toBe(7.0);
    $this->get(route('gudang.transfer.show', $st))
        ->assertOk()
        ->assertSee('Selisih menunggu keputusan')
        ->assertSee('<td class="py-3 px-4 text-right font-mono text-[#15803d] font-semibold">7</td>', false);

    $this->post(route('gudang.transfer.resolve-shortage', $line), ['resolution' => 'return', 'note' => 'Dikirim minggu depan'])
        ->assertSessionHas('success');
    expect($st->fresh()->status)->toBe('Completed');
});

it('putuskan selisih hanya Owner / Inventory Manager: peran lain ditolak 403 & tombol tidak tampil, centang tidak bisa diberikan', function () {
    $staff = Role::firstOrCreate(['name' => 'Warehouse Staff', 'guard_name' => 'web']);
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'response stock transfer', 'guard_name' => 'web']);
    $staff->givePermissionTo('response stock transfer');
    $user = User::factory()->create(['cabang_id' => $this->ctx['cabang']->id]);
    $user->assignRole($staff);
    [$st, , $shipment] = rsTransfer($this->ctx, $this->tujuan, 10);
    $line = $shipment->items->first();
    $this->svc->receiveShipment($shipment, null, [$line->id => 8], '2 belum dimuat');

    $this->actingAs($user)->get(route('gudang.transfer.show', $st))->assertOk()
        ->assertSee('Menunggu keputusan Owner / Inventory Manager')->assertDontSee('Catat sebagai Kerugian</button>', false);
    $this->post(route('gudang.transfer.resolve-shortage', $line), ['resolution' => 'loss', 'note' => 'Coba putuskan'])->assertForbidden();
    expect($line->fresh()->hasPendingShortage())->toBeTrue();

    \App\Support\AccessManager::saveRoleKeys($staff, ['gudang.transfer.view', 'gudang.transfer.resolve']);
    expect(\App\Support\AccessManager::roleKeys($staff->fresh()))->not->toContain('gudang.transfer.resolve');

    $manager = Role::firstOrCreate(['name' => 'Inventory Manager', 'guard_name' => 'web']);
    $manager->givePermissionTo('response stock transfer');
    $mgr = User::factory()->create(['cabang_id' => $this->ctx['cabang']->id]);
    $mgr->assignRole($manager);
    $this->actingAs($mgr)->post(route('gudang.transfer.resolve-shortage', $line), ['resolution' => 'loss', 'note' => 'Pecah di jalan'])
        ->assertSessionHas('success');
    expect($line->fresh()->shortage_resolution)->toBe('loss');
});

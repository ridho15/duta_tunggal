<?php

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('nonaktifkan massal per awalan: cek dulu tanpa mengubah, --execute menonaktifkan, produk dengan SO terbuka dilewati', function () {
    $ctx = stkContext();
    $own = $ctx['product'];
    $own->update(['sku' => 'DT-PTR-001']);
    $foreign = Product::factory()->create(['sku' => 'DT-PTRB-001', 'is_active' => true]);
    $foreignInSo = Product::factory()->create(['sku' => 'DT-PTRB-002', 'is_active' => true]);
    stkSaleOrder($ctx, 1, [], ['product_id' => $foreignInSo->id]);

    $this->artisan('produk:nonaktifkan-massal', ['--awalan' => ['DT-PTRB']])->assertSuccessful();
    expect($foreign->fresh()->is_active)->toBeTrue();

    $this->artisan('produk:nonaktifkan-massal', ['--awalan' => ['DT-PTRB'], '--execute' => true])->assertSuccessful();
    expect($foreign->fresh()->is_active)->toBeFalse()
        ->and($foreignInSo->fresh()->is_active)->toBeTrue()
        ->and($own->fresh()->is_active)->toBeTrue()
        ->and(Product::withoutGlobalScopes()->whereKey($foreign->id)->exists())->toBeTrue();

    $this->artisan('produk:nonaktifkan-massal', ['--awalan' => ['DT']])->assertFailed();
});

it('mengabaikan cabang, produk, gudang, dan baris stok yang sudah di-soft-delete', function () {
    $ctx = stkContext();
    $cabangDeleted = \App\Models\Cabang::create([
        'kode' => 'CAB-SOFTDEL',
        'nama' => 'Cabang Dihapus',
        'alamat' => 'Jl. Dihapus',
        'status' => true,
    ]);
    $cabangDeleted->delete();

    $this->artisan('produk:nonaktifkan-massal', ['--cabang' => 'CAB-SOFTDEL'])->assertFailed();

    $whDeleted = \App\Models\Warehouse::factory()->create([
        'cabang_id' => $ctx['cabang']->id,
        'status' => 1,
    ]);
    $prodWithDeletedWhStock = Product::factory()->create(['sku' => 'DEL-WH-001', 'is_active' => true]);
    $stockRow = \App\Models\InventoryStock::create([
        'product_id' => $prodWithDeletedWhStock->id,
        'warehouse_id' => $whDeleted->id,
        'qty_available' => 25,
        'qty_reserved' => 0,
    ]);
    $whDeleted->delete();

    $prodSoftDeleted = Product::factory()->create(['sku' => 'DEL-WH-002', 'is_active' => true]);
    $prodSoftDeleted->delete();

    $this->artisan('produk:nonaktifkan-massal', ['--awalan' => ['DEL-WH'], '--execute' => true])
        ->assertSuccessful()
        ->doesntExpectOutputToContain('25')
        ->doesntExpectOutputToContain('punya stok di gudang aktif')
        ->expectsOutputToContain('1 produk dinonaktifkan');

    expect($prodWithDeletedWhStock->fresh()->is_active)->toBeFalse()
        ->and(Product::withTrashed()->find($prodSoftDeleted->id)->is_active)->toBeTrue();

    unset($stockRow);
});

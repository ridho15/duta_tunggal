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

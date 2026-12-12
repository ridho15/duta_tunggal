<?php

/**
 * Harga khusus Tipe 2 (Rey 12 Des 2026): diskon % per kategori produk, otomatis jadi diskon di SO/Penawaran
 * untuk customer yang dicentang Tipe 2. Aturan harga batas tetap berlaku (diskon tidak menembus batas tanpa approval).
 */

use App\Models\ProductCategory;
use Spatie\Permission\Models\Role;

it('kategori menyimpan Diskon Tipe 2, customer menyimpan centang Tipe 2, dan form SO/Penawaran menerimanya', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $this->actingAs($ctx['user']);

    $cat = ProductCategory::create(['kode' => 'BUAH', 'name' => 'Buah', 'kenaikan_harga' => 0]);
    $this->put(route('master.kategori.update', $cat), ['kode' => 'BUAH', 'name' => 'Buah', 'kenaikan_harga' => 0, 'diskon_tipe_2' => 5])
        ->assertSessionHasNoErrors();
    expect((float) $cat->fresh()->diskon_tipe_2)->toBe(5.0);

    $ctx['product']->forceFill(['product_category_id' => $cat->id, 'name' => 'Apel Tipe2'])->save();
    $this->getJson(route('penjualan.so.products.search', ['q' => 'Apel Tipe2']))->assertOk()
        ->assertJsonPath('products.0.tipe2_discount', 5);

    $customer = $ctx['customer'];
    $customer->forceFill(['is_tipe_2' => true])->save();
    expect($customer->fresh()->is_tipe_2)->toBeTruthy();

    $this->get(route('penjualan.so.create'))->assertOk()->assertSee('tipe2CustomerIds', false)->assertSee('[' . $customer->id . ']', false);
    $this->get(route('penjualan.quotations.create'))->assertOk()->assertSee('tipe2CustomerIds', false);
});

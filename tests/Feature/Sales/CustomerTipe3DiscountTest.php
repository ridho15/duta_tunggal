<?php

/**
 * Harga khusus Tipe 3 (Rey 29 Des 2026): sama seperti Tipe 2, dengan diskon % kategori sendiri.
 * Satu customer hanya satu tipe harga.
 */

use App\Models\Customer;
use App\Models\ProductCategory;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Support\ProductPriceLimitation;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $this->ctx['user']->assignRole('Super Admin');
    $this->actingAs($this->ctx['user']);
    // Harga jual 10.000, harga batas 9.000, modal 6.000; Tipe 2 = 8.500, Tipe 3 = 8.000
    $this->cat = ProductCategory::create(['kode' => 'T3' . random_int(100, 999), 'name' => 'Kat Tipe 3', 'kenaikan_harga' => 0, 'diskon_tipe_2' => 15, 'diskon_tipe_3' => 20]);
    $this->ctx['product']->forceFill(['product_category_id' => $this->cat->id, 'name' => 'Barang Uji T3', 'sell_price' => 10000, 'cost_price' => 6000, 'harga_batas' => 10])->save();
    $this->form = fn (array $o) => $o + ['code' => $this->ctx['customer']->code ?: 'C-T3', 'name' => 'Cust T3', 'perusahaan' => 'PT T3', 'nik_npwp' => '123', 'address' => 'Jl. Uji',
        'phone' => '0812', 'tipe' => 'PKP', 'tipe_pembayaran' => 'Kredit', 'tempo_kredit' => 30, 'kredit_limit' => 1000000];
});

it('kategori menyimpan Diskon Tipe 3 dan pencarian produk mengirim diskon & batas harganya', function () {
    $this->put(route('master.kategori.update', $this->cat), ['kode' => $this->cat->kode, 'name' => 'Kat', 'kenaikan_harga' => 0, 'diskon_tipe_2' => 15, 'diskon_tipe_3' => 25])
        ->assertSessionHasNoErrors();
    expect((float) $this->cat->fresh()->diskon_tipe_3)->toBe(25.0)->and((float) $this->cat->fresh()->diskon_tipe_2)->toBe(15.0);

    $this->getJson(route('penjualan.so.products.search', ['q' => 'Barang Uji T3']))->assertOk()
        ->assertJsonPath('products.0.tipe2_discount', 15)->assertJsonPath('products.0.tipe3_discount', 25)
        ->assertJsonPath('products.0.bottom_price_tipe2', 8500)->assertJsonPath('products.0.bottom_price_tipe3', 7500);
    $this->get(route('master.kategori.edit', $this->cat))->assertOk()->assertSee('Diskon Tipe 3 (%)');
});

it('customer bisa pindah dari Tipe 2 ke Tipe 3, centang yang dicabut tersimpan, dan tidak bisa dua tipe', function () {
    $c = $this->ctx['customer'];
    $c->forceFill(['is_tipe_2' => true])->save();

    $this->put(route('master.customers.update', $c), ($this->form)(['is_tipe_3' => 1]))->assertSessionHasNoErrors();
    expect($c->fresh()->tipeHarga())->toBe(3)->and((bool) $c->fresh()->is_tipe_2)->toBeFalse();

    $this->put(route('master.customers.update', $c), ($this->form)(['is_tipe_2' => 1, 'is_tipe_3' => 1]))->assertSessionHasErrors('is_tipe_3');
    expect($c->fresh()->tipeHarga())->toBe(3);
    expect(fn () => $c->fresh()->update(['is_tipe_2' => true]))->toThrow(\Illuminate\Validation\ValidationException::class);

    $this->put(route('master.customers.update', $c), ($this->form)([]))->assertSessionHasNoErrors();
    expect($c->fresh()->tipeHarga())->toBeNull();

    $this->post(route('master.customers.store'), ($this->form)(['code' => 'C-T3-BARU', 'name' => 'Baru T3', 'perusahaan' => 'PT Baru T3', 'nik_npwp' => '998877', 'phone' => '0899', 'is_tipe_3' => 1]))->assertSessionHasNoErrors();
    expect(Customer::where('code', 'C-T3-BARU')->firstOrFail()->tipeHarga())->toBe(3);
});

it('batas harga Tipe 3 mengikuti diskon Tipe 3, terpisah dari Tipe 2; modal tetap batas mutlak', function () {
    $p = $this->ctx['product']->fresh();
    $min = fn (array $a) => ProductPriceLimitation::getMinimumAllowedPrice($p, new Customer($a));
    expect($min([]))->toBe(9000.0)->and($min(['is_tipe_2' => true]))->toBe(8500.0)->and($min(['is_tipe_3' => true]))->toBe(8000.0);

    $t3 = new Customer(['is_tipe_3' => true]);
    expect(ProductPriceLimitation::validatePrice($p, 10000, 20, $t3))->toBeNull()
        ->and(ProductPriceLimitation::validatePrice($p, 10000, 21, $t3))->toContain('Tipe 3');

    $this->cat->update(['diskon_tipe_3' => 60]);
    expect(ProductPriceLimitation::getMinimumAllowedPrice($p->fresh(), $t3))->toBe(6000.0);
});

it('penawaran Tipe 3: tepat harga Tipe 3 tidak di bawah batas, di bawahnya perlu approval', function () {
    $this->ctx['customer']->forceFill(['is_tipe_3' => true])->save();
    $make = function (float $disc) {
        $q = Quotation::factory()->create(['customer_id' => $this->ctx['customer']->id, 'cabang_id' => $this->ctx['cabang']->id, 'status' => 'draft', 'created_by' => $this->ctx['user']->id]);
        QuotationItem::factory()->create(['quotation_id' => $q->id, 'product_id' => $this->ctx['product']->id, 'quantity' => 1, 'unit_price' => 10000, 'discount' => $disc, 'tax' => 0, 'tax_type' => 'None']);

        return $q->fresh();
    };
    expect($make(20)->hasBelowFloorPrice())->toBeFalse()->and($make(21)->hasBelowFloorPrice())->toBeTrue();
});

it('label Tipe 3 tampil di form, daftar dan detail SO & Penawaran', function () {
    $this->ctx['customer']->forceFill(['is_tipe_3' => true])->save();
    [$so] = stkSaleOrder($this->ctx, 1);
    $q = Quotation::factory()->create(['customer_id' => $this->ctx['customer']->id, 'cabang_id' => $this->ctx['cabang']->id]);
    foreach ([route('penjualan.so.show', $so), route('penjualan.so.index'), route('penjualan.quotations.show', $q), route('penjualan.quotations.index')] as $url) {
        $this->get($url)->assertOk()->assertSee('title="Customer Tipe 3', false)->assertDontSee('title="Customer Tipe 2', false);
    }
    foreach (['so' => 'penjualan.so.create', 'qo' => 'penjualan.quotations.create'] as $k => $r) {
        $html = $this->get(route($r))->assertOk()->assertSee('id="tipe3Badge"', false)->getContent();
        expect($html)->toContain('tipe3CustomerIds = new Set([' . $this->ctx['customer']->id . '])');
        if ($dir = getenv('DUMP_FORM')) {
            file_put_contents("$dir/$k.html", $html);
        }
    }
});

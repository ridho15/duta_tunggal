<?php

/**
 * Keputusan Ko Handy 09 Nov 2026 butir 5: harga di bawah batas DITOLAK saat SO disimpan. Harga di bawah batas hanya sah lewat
 * Penawaran (Quotation) yang sudah di-approve.
 */

use App\Models\Currency;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SaleOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function floorPayload(array $ctx, float $price, array $extra = []): array
{
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);

    return array_merge([
        'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'order_date' => now()->toDateString(),
        'tipe_pengiriman' => 'Kirim Langsung', 'currency_id' => $idr->id, 'action' => 'draft',
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => $price, 'discount' => 0, 'tax_type' => 'None']],
    ], $extra);
}

function floorContext(): array
{
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000, 'harga_batas' => 10])->save();   // batas 10% → 9.000
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'Bebas'])->save();

    return $ctx;
}

it('harga di bawah batas ditolak saat simpan; tepat di batas lolos', function () {
    $ctx = floorContext();

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), floorPayload($ctx, 8500))
        ->assertSessionHasErrors('items.0.unit_price');
    expect(SaleOrder::count())->toBe(0);

    $this->post(route('penjualan.so.store'), floorPayload($ctx, 9000))->assertSessionHasNoErrors();
    expect(SaleOrder::count())->toBe(1);
});

it('diskon yang membuat harga efektif di bawah batas juga ditolak', function () {
    $ctx = floorContext();
    $payload = floorPayload($ctx, 10000);
    $payload['items'][0]['discount'] = 15;   // efektif 8.500

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), $payload)->assertSessionHasErrors('items.0.unit_price');
});

it('harga di bawah batas dari Penawaran yang sudah di-approve diterima; dari Penawaran belum di-approve ditolak', function () {
    $ctx = floorContext();
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_REQUEST_APPROVE]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 8500, 'discount' => 0]);

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), floorPayload($ctx, 8500, ['quotation_id' => $quotation->id]))
        ->assertSessionHasErrors('items.0.unit_price');

    $quotation->update(['status' => Quotation::STATUS_APPROVE]);

    // Lebih rendah dari harga penawaran yang disetujui tetap ditolak
    $this->post(route('penjualan.so.store'), floorPayload($ctx, 8000, ['quotation_id' => $quotation->id]))
        ->assertSessionHasErrors('items.0.unit_price');

    $this->post(route('penjualan.so.store'), floorPayload($ctx, 8500, ['quotation_id' => $quotation->id]))->assertSessionHasNoErrors();
    expect(SaleOrder::where('quotation_id', $quotation->id)->count())->toBe(1);
});

it('Kasir bisa menyetujui SO dari Penawaran yang sudah di-approve walau harganya di bawah batas (juga setelah penawaran kedaluwarsa)', function () {
    $ctx = floorContext();
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_APPROVE]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 8500, 'discount' => 0]);
    [$so] = stkSaleOrder($ctx, 2, ['status' => 'request_approve', 'quotation_id' => $quotation->id, 'total_amount' => 17000]);
    $so->saleOrderItem()->update(['unit_price' => 8500, 'discount' => 0]);
    $so->unsetRelation('saleOrderItem');

    $kasir = ctlUser($ctx, \App\Services\ApprovalControlService::CASHIER_ROLE);
    $service = app(\App\Services\ApprovalControlService::class);
    expect($so->priceLimitViolations())->toBe([])
        ->and($service->canApproveSaleOrder($kasir, $so)['allowed'])->toBeTrue();

    $quotation->update(['status' => Quotation::STATUS_EXPIRED]);
    expect($so->fresh()->priceLimitViolations())->toBe([]);

    // Harga SO lebih rendah dari harga penawaran: tetap pelanggaran, naik ke atasan
    $so->saleOrderItem()->update(['unit_price' => 8000]);
    expect($so->fresh()->priceLimitViolations())->not->toBe([])
        ->and($service->canApproveSaleOrder($kasir, $so->fresh())['allowed'])->toBeFalse();

    // SO tanpa penawaran dengan harga di bawah batas tetap naik ke atasan
    $so->forceFill(['quotation_id' => null])->saveQuietly();
    $so->saleOrderItem()->update(['unit_price' => 8500]);
    expect($so->fresh()->priceLimitViolations())->not->toBe([]);
});

it('SO yang masih punya DO aktif tidak bisa dibatalkan; setelah DO ditutup bisa', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 10);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');
    $service = app(\App\Services\SalesOrderService::class);

    expect(fn () => $service->cancel($so->fresh()))->toThrow(\Illuminate\Validation\ValidationException::class, $do->do_number);
    expect($so->fresh()->status)->not->toBe('canceled');

    $do->update(['status' => 'closed']);
    $service->cancel($so->fresh());
    expect($so->fresh()->status)->toBe('canceled');
});

/** Kategori dengan diskon Tipe 2 20% → harga Tipe 2 Rp 8.000 (di bawah harga batas Rp 9.000). */
function floorTipe2(array &$ctx, bool $tipe2 = true, float $diskon = 20): void
{
    $cat = \App\Models\ProductCategory::create(['name' => 'Kat Tipe 2 ' . uniqid(), 'kode' => 'T2' . random_int(100, 999), 'kenaikan_harga' => 0, 'diskon_tipe_2' => $diskon]);
    $ctx['product']->forceFill(['product_category_id' => $cat->id])->save();
    $ctx['customer']->forceFill(['is_tipe_2' => $tipe2])->save();
}

it('3 level harga: customer Tipe 2 boleh sampai harga Tipe 2, di bawahnya ditolak; customer biasa tetap di harga batas', function () {
    $ctx = floorContext();
    floorTipe2($ctx);

    // Tipe 2: Rp 8.000 (= harga Tipe 2) lolos walau di bawah harga batas Rp 9.000
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), floorPayload($ctx, 8000))->assertSessionHasNoErrors();
    expect(SaleOrder::count())->toBe(1);

    // Di bawah harga Tipe 2 ditolak, pesannya menyebut Tipe 2
    $this->post(route('penjualan.so.store'), floorPayload($ctx, 7900))->assertSessionHasErrors('items.0.unit_price');
    expect(session('errors')->first('items.0.unit_price'))->toContain('Tipe 2');

    // Customer yang sama tanpa centang Tipe 2: Rp 8.500 ditolak (batas Rp 9.000)
    $ctx['customer']->forceFill(['is_tipe_2' => false])->save();
    $this->post(route('penjualan.so.store'), floorPayload($ctx, 8500))->assertSessionHasErrors('items.0.unit_price');
    expect(SaleOrder::count())->toBe(1);
});

it('harga Tipe 2 lebih tinggi dari harga batas: Tipe 2 tetap boleh sampai harga batas; modal tetap batas mutlak', function () {
    $ctx = floorContext();
    floorTipe2($ctx, true, 5);   // harga Tipe 2 Rp 9.500 > harga batas Rp 9.000
    $p = $ctx['product']->fresh();
    $tipe2 = $ctx['customer']->fresh();
    expect(\App\Support\ProductPriceLimitation::getMinimumAllowedPrice($p, $tipe2))->toBe(9000.0);

    $ctx['product']->productCategory->update(['diskon_tipe_2' => 50]);   // harga Tipe 2 Rp 5.000 < modal Rp 6.000
    expect(\App\Support\ProductPriceLimitation::getMinimumAllowedPrice($ctx['product']->fresh(), $tipe2))->toBe(6000.0)
        ->and(\App\Support\ProductPriceLimitation::getMinimumAllowedPrice($ctx['product']->fresh()))->toBe(9000.0);
});

it('penawaran Tipe 2 di bawah harga Tipe 2: hanya peran dengan centang yang bisa approve, dan tercatat di Laporan Bypass', function () {
    $ctx = floorContext();
    floorTipe2($ctx);
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $make = function (float $price) use ($ctx, $idr) {
        $q = Quotation::create([
            'quotation_number' => 'QO-T2-' . uniqid(), 'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
            'date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(), 'currency_id' => $idr->id,
            'status' => Quotation::STATUS_REQUEST_APPROVE, 'total_amount' => $price * 2,
        ]);
        QuotationItem::create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => $price, 'discount' => 0, 'tax' => 0, 'tax_type' => 'None', 'total_price' => $price * 2]);

        return $q->fresh();
    };

    expect($make(8000)->hasBelowFloorPrice())->toBeFalse();   // tepat harga Tipe 2
    $below = $make(7500);
    expect($below->hasBelowFloorPrice())->toBeTrue();

    $manager = ctlUser($ctx, 'Sales Manager');
    expect(app(\App\Policies\QuotationPolicy::class)->mayApproveBelowFloor($manager))->toBeFalse();

    $role = \Spatie\Permission\Models\Role::findByName('Sales Manager', 'web');
    \App\Support\AccessDefaults::ensurePermissions();
    \App\Support\AccessDefaults::installFor($role);
    $role->givePermissionTo(\App\Support\Access::PREFIX . 'penjualan.quotations.approve-below-floor');
    \App\Support\Access::flush();
    app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    expect(app(\App\Policies\QuotationPolicy::class)->mayApproveBelowFloor($manager->fresh()))->toBeTrue();

    $this->actingAs(ctlUser($ctx, 'Owner'));
    app(\App\Services\QuotationService::class)->approve($below);
    $log = \App\Models\ApprovalOverride::where('document_type', 'quotation')->where('document_id', $below->id)->sole();
    expect($log->context['kind'])->toBe('below_floor_price')
        ->and($log->reason)->toContain('Tipe 2')
        ->and(\App\Services\Reports\Center\OverrideReport::kindLabel('below_floor_price'))->toContain('di bawah harga batas');
});

it('approve otomatis penawaran: harga sesuai batas langsung Disetujui; di bawah batas, di atas batas nilai, atau dimatikan tetap menunggu', function () {
    $ctx = floorContext();
    floorTipe2($ctx);   // Tipe 2: batas Rp 8.000
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $this->actingAs($ctx['user']);
    $submit = function (float $price) use ($ctx, $idr) {
        $q = Quotation::create([
            'quotation_number' => 'QO-AUTO-' . uniqid(), 'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
            'date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(), 'currency_id' => $idr->id,
            'status' => Quotation::STATUS_DRAFT, 'total_amount' => $price * 2,
        ]);
        QuotationItem::create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => $price, 'discount' => 0, 'tax' => 0, 'tax_type' => 'None', 'total_price' => $price * 2]);
        app(\App\Services\QuotationService::class)->requestApprove($q);

        return $q->fresh();
    };

    $ok = $submit(8000);   // tepat harga Tipe 2
    expect($ok->status)->toBe(Quotation::STATUS_APPROVE)
        ->and($ok->approve_by)->toBeNull()
        ->and($ok->auto_approved_reason)->toContain('Tipe 2');

    expect($submit(7900)->status)->toBe(Quotation::STATUS_REQUEST_APPROVE);   // di bawah harga Tipe 2

    \App\Models\AppSetting::set(\App\Services\QuotationAutoApproval::KEY_MAX, '10000');   // nilai 16.000 > batas 10.000
    expect($submit(8000)->status)->toBe(Quotation::STATUS_REQUEST_APPROVE);

    \App\Models\AppSetting::set(\App\Services\QuotationAutoApproval::KEY_MAX, '0');
    \App\Models\AppSetting::set(\App\Services\QuotationAutoApproval::KEY_ENABLED, '0');
    expect($submit(9000)->status)->toBe(Quotation::STATUS_REQUEST_APPROVE);
});

it('Owner mengatur approve otomatis penawaran di Aturan Persetujuan', function () {
    $ctx = floorContext();
    $this->actingAs(ctlUser($ctx, 'Owner'))->put(route('settings.approval-rules.auto-so'), [
        'auto_max' => '0', 'quote_auto_present' => '1', 'quote_auto_max' => '25.000.000',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(\App\Services\QuotationAutoApproval::enabled())->toBeFalse()   // centang tidak dikirim = dimatikan
        ->and(\App\Services\QuotationAutoApproval::maxAmount())->toBe(25000000.0);
});

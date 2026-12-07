<?php

/**
 * Bug staging 7 Des 2026: QO-20261207-0017 dipakai dua customer (nomor dari form dipakai apa adanya) dan satu penawaran
 * menghasilkan dua SO-00033 (simpan ganda). Nomor kini diambil saat simpan di bawah kunci; penawaran hanya untuk satu SO aktif.
 */

use App\Models\Currency;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SaleOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('nomor penawaran dari form yang sudah dipakai user lain diganti nomor berikutnya', function () {
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000])->save();
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $owner = ctlUser($ctx, 'Owner', ['create quotation', 'view any quotation', 'view quotation']);
    $payload = fn (string $number) => [
        'quotation_number' => $number, 'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
        'date' => now()->toDateString(), 'currency_id' => $idr->id, 'action' => 'draft',
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 1, 'unit_price' => 10000]],
    ];
    $form = 'QO-' . now()->format('Ymd') . '-0017';   // dua user membuka form bersamaan: nomor yang tampil sama

    $this->actingAs($owner)->post(route('penjualan.quotations.store'), $payload($form))->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('penjualan.quotations.store'), $payload($form))->assertSessionHasNoErrors();

    $numbers = Quotation::orderBy('id')->pluck('quotation_number')->all();
    expect($numbers)->toHaveCount(2)->and($numbers[0])->toBe($form)->and($numbers[1])->not->toBe($form)
        ->and(array_unique($numbers))->toHaveCount(2);
});

it('penawaran yang sudah menjadi SO aktif tidak bisa dibuatkan SO kedua (klik ganda)', function () {
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000, 'harga_batas' => 0])->save();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'Bebas'])->save();
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_APPROVE, 'valid_until' => now()->addDays(10)]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0]);
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $payload = [
        'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'order_date' => now()->toDateString(),
        'tipe_pengiriman' => 'Kirim Langsung', 'currency_id' => $idr->id, 'action' => 'draft', 'quotation_id' => $quotation->id,
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0, 'tax_type' => 'None']],
    ];

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), $payload)->assertSessionHasErrors('quotation_id');

    expect(SaleOrder::where('quotation_id', $quotation->id)->count())->toBe(1);
});

it('perintah server membatalkan SO dobel yang dibuat belakangan, yang lain tetap', function () {
    $ctx = stkContext();
    [$first] = stkSaleOrder($ctx, 1, ['status' => 'approved', 'so_number' => 'SO-00033']);
    [$second] = stkSaleOrder($ctx, 1, ['status' => 'approved', 'so_number' => 'SO-00033']);

    $this->artisan('sales:cancel-duplicate-so', ['so_number' => 'SO-00033'])->assertSuccessful();
    expect($second->fresh()->status)->toBe('approved');   // mode cek tidak mengubah apa pun

    $this->artisan('sales:cancel-duplicate-so', ['so_number' => 'SO-00033', '--execute' => true, '--reason' => 'SO dobel, keputusan Owner'])
        ->assertSuccessful();
    expect($second->fresh()->status)->toBe('canceled')
        ->and($second->fresh()->notes)->toContain('SO dobel, keputusan Owner')
        ->and($first->fresh()->status)->toBe('approved');

    // Sisa satu yang aktif: tidak boleh dibatalkan lagi
    $this->artisan('sales:cancel-duplicate-so', ['so_number' => 'SO-00033', '--id' => $first->id, '--execute' => true, '--reason' => 'coba lagi'])
        ->assertFailed();
    expect($first->fresh()->status)->toBe('approved');
});

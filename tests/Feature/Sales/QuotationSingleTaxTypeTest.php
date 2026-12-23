<?php

/**
 * SO-00915 / INV-20261221-0001 (Ko Handy 21 Des 2026): penawaran dengan baris "0% (None)" di antara baris PPN Included.
 * SO dari penawaran memakai tipe pajak baris pertama untuk semua barang, sehingga PPN seluruh invoice menjadi 0.
 */

use App\Models\Currency;
use App\Models\Quotation;
use App\Models\QuotationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('penawaran dengan tipe pajak berbeda antar barang ditolak dengan penyebab dan solusi', function () {
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000])->save();
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $owner = ctlUser($ctx, 'Owner', ['create quotation', 'view any quotation', 'view quotation']);
    $payload = fn (array $types) => [
        'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
        'date' => now()->toDateString(), 'currency_id' => $idr->id, 'action' => 'draft',
        'items' => array_map(fn ($t) => ['product_id' => $ctx['product']->id, 'quantity' => 1, 'unit_price' => 10000, 'tax_type' => $t], $types),
    ];

    $this->actingAs($owner)->post(route('penjualan.quotations.store'), $payload(['None', 'PPN Included']))
        ->assertSessionHasErrors(['items' => 'Tipe pajak barang berbeda-beda (0% (None), 11% Inklusif). Solusi: samakan kolom Pajak di semua barang, biasanya 11% Inklusif. Satu penawaran hanya boleh satu tipe pajak, karena SO dan invoice memakai satu tipe pajak.']);
    expect(Quotation::count())->toBe(0);

    $this->post(route('penjualan.quotations.store'), $payload(['PPN Included', 'Inklusif']))->assertSessionHasNoErrors();
    expect(Quotation::count())->toBe(1);
});

it('SO dari penawaran lama yang campur tipe pajak memakai tipe berpajak, bukan baris pertama', function () {
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000, 'harga_batas' => 0])->save();
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_APPROVE, 'valid_until' => now()->addDays(10)]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0, 'tax_type' => 'None']);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 0, 'tax_type' => 'PPN Included']);

    $html = $this->actingAs($ctx['user'])->get(route('penjualan.so.create', ['quotation_id' => $quotation->id]))->assertOk()->getContent();
    expect($html)->toMatch('/<option value="Inklusif"\s+selected/');
});

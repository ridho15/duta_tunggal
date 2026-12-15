<?php

/**
 * Ko Handy 15 Des 2026: alamat kirim (ship to) diisi saat membuat Surat Jalan, karena di fase SO cara & alamat kirim belum final.
 */

use App\Models\SuratJalan;
use App\Services\SuratJalanDocumentBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function shipToCtx(): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5, ['created_by' => $ctx['user']->id]);
    $so->update(['shipped_to' => 'Alamat dari SO', 'shipping_recipient_name' => null, 'shipping_recipient_phone' => null]);
    $ctx['so'] = $so;
    $ctx['do'] = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');

    return $ctx;
}

function shipToStore($test, array $ctx, array $extra = []): SuratJalan
{
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$ctx['do']->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ] + $extra)->assertSessionHasNoErrors();

    return SuratJalan::query()->latest('id')->firstOrFail();
}

it('alamat kirim yang diisi saat membuat SJ tercetak di "Dikirim ke", menggantikan alamat SO', function () {
    $ctx = shipToCtx();
    $sj = shipToStore($this, $ctx, [
        'ship_to_address' => '  SPINDO Warehouse, Jl. Daan Mogot KM 18, Jakarta Barat ',
        'ship_to_recipient' => 'PT Abhipraya Bumi Persada / Bpk. Adi',
        'ship_to_phone' => '+62 852-1200-1666',
    ]);

    expect($sj->ship_to_address)->toBe('SPINDO Warehouse, Jl. Daan Mogot KM 18, Jakarta Barat');
    $doc = app(SuratJalanDocumentBuilder::class)->build($sj->fresh());
    expect($doc['addresses'])->toBe(['SPINDO Warehouse, Jl. Daan Mogot KM 18, Jakarta Barat'])
        ->and($doc['recipient_names'])->toBe(['PT Abhipraya Bumi Persada / Bpk. Adi'])
        ->and($doc['recipient_phones'])->toBe(['+62 852-1200-1666'])
        ->and($doc['delivery']['destination_address'])->toBe('SPINDO Warehouse, Jl. Daan Mogot KM 18, Jakarta Barat');

    $this->get(route('penjualan.sj.show', $sj))->assertOk()->assertSee('SPINDO Warehouse');
    $this->get(route('penjualan.sj.pdf', $sj))->assertOk();
    expect($ctx['so']->fresh()->shipped_to)->toBe('Alamat dari SO');   // SO tidak diubah
});

it('tanpa isian, SJ tetap memakai alamat kirim SO seperti sebelumnya', function () {
    $ctx = shipToCtx();
    $sj = shipToStore($this, $ctx);

    expect($sj->ship_to_address)->toBeNull();
    expect(app(SuratJalanDocumentBuilder::class)->build($sj->fresh())['addresses'])->toBe(['Alamat dari SO']);
});

it('form Buat SJ menampilkan isian Dikirim ke yang terisi dari SO', function () {
    $ctx = shipToCtx();
    $this->actingAs($ctx['user'])->get(route('penjualan.sj.create', ['so_id' => $ctx['so']->id]))->assertOk()
        ->assertSee('name="ship_to_address"', false)->assertSee('name="ship_to_recipient"', false)
        ->assertSee('name="ship_to_phone"', false)->assertSee('Alamat dari SO');
});

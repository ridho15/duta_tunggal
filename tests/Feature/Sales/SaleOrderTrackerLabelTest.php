<?php

use App\Models\SuratJalan;
use Illuminate\Foundation\Testing\RefreshDatabase;

// SO-00866 (Ko Handy 20 Des 2026): SO disetujui yang seluruh barangnya sudah ber-DO tidak lagi berlabel
// "Siap dibuatkan DO", dan Surat Jalan yang dibatalkan tidak dihitung di tracker SO.

uses(RefreshDatabase::class);

it('SO dengan DO lengkap berlabel DO lengkap dan SJ dibatalkan tidak dianggap terbit', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');
    $sj = SuratJalan::create(['sj_number' => 'SJ-BATAL-1', 'cabang_id' => $ctx['cabang']->id, 'status' => SuratJalan::STATUS_CANCELLED, 'issued_at' => now(), 'cancelled_at' => now()]);
    $sj->deliveryOrder()->attach($do->id);
    expect($so->fresh()->status)->toBe('approved');

    $this->actingAs($ctx['user']);
    $html = $this->get(route('penjualan.so.show', $so))->assertOk()->getContent();
    expect($html)->toContain('Disetujui · DO lengkap')
        ->toContain('SJ-BATAL-1 (dibatalkan)')
        ->toContain('Belum ada SJ')
        ->not->toContain('Siap dibuatkan DO');

    $this->get(route('penjualan.so.index'))->assertOk()->assertSee('DO lengkap')->assertDontSee('Siap buat DO');

    $sj->update(['status' => SuratJalan::STATUS_ISSUED, 'cancelled_at' => null]);
    $this->get(route('penjualan.so.show', $so))->assertOk()->assertSee('SJ Terbit')->assertDontSee('(dibatalkan)');
});

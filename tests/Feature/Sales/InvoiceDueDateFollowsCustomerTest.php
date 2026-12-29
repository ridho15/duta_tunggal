<?php

/** Ko Handy 29 Des 2026: jatuh tempo bawaan di form Buat Faktur mengikuti Tempo Kredit Master Customer, bukan tetap 30 hari. */

use App\Models\SuratJalan;
use Spatie\Permission\Models\Role;

it('form Buat Faktur menerima tempo kredit customer dan mengisi jatuh tempo darinya', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['customer']->update(['tempo_kredit' => 45]);
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$so, $soItem] = stkSaleOrder($ctx, 10);
    $do = stkDeliveryOrder($ctx, $so, $soItem, 10, 'approved');
    $this->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();

    $res = $this->get(route('penjualan.invoices.create', ['so_id' => $so->id, 'sj_id' => SuratJalan::latest('id')->value('id')]))->assertOk();
    $map = $res->viewData('groupedSJs');
    expect((int) $map[$so->id]['customer']->tempo_kredit)->toBe(45);
    $res->assertSee('data.customer?.tempo_kredit', false)->assertSee('id="tempoHint"', false);
    if ($dump = getenv('DUMP_HTML')) {
        file_put_contents("$dump/inv.html", $res->getContent());
        file_put_contents("$dump/quo.html", $this->get(route('penjualan.quotations.create'))->getContent());
    }
});

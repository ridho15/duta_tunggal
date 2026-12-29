<?php

/** Ko Handy 29 Des 2026: jatuh tempo faktur mengikuti Tempo Kredit Master Customer; tempo lain hanya lewat Penawaran yang disetujui. */

use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\SuratJalan;
use App\Services\DocumentPrintBuilder;
use Spatie\Permission\Models\Role;

function tempoSj($test, array $so = []): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['customer']->update(['tempo_kredit' => 45]);
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$order, $soItem] = stkSaleOrder($ctx, 10, is_callable($so[0] ?? null) ? $so[0]($ctx) : $so);
    $do = stkDeliveryOrder($ctx, $order, $soItem, 10, 'approved');
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();

    return [$ctx, $order, SuratJalan::latest('id')->firstOrFail()];
}

function tempoInvoice($test, array $ctx, SuratJalan $sj): Invoice
{
    // due_date yang dikirim browser diabaikan
    $test->post(route('penjualan.invoices.store'), ['surat_jalan_ids' => [$sj->id], 'invoice_date' => '2026-12-20', 'due_date' => '2027-06-30', 'cabang_id' => $ctx['cabang']->id])
        ->assertSessionHasNoErrors();

    return Invoice::latest('id')->firstOrFail();
}

it('SO langsung: jatuh tempo mengikuti Master Customer, bukan tempo SO lama atau kiriman browser', function () {
    [$ctx, $so, $sj] = tempoSj($this);   // stkSaleOrder menyimpan tempo 30, master 45

    $res = $this->get(route('penjualan.invoices.create', ['so_id' => $so->id, 'sj_id' => $sj->id]))->assertOk();
    expect($res->viewData('groupedSJs')[$so->id])->toMatchArray(['tempo' => 45, 'tempo_khusus' => false, 'tempo_master_kosong' => false]);
    if ($dump = getenv('DUMP_HTML')) {
        file_put_contents("$dump/inv.html", $res->getContent());
        file_put_contents("$dump/quo.html", $this->get(route('penjualan.quotations.create'))->getContent());
    }

    expect(tempoInvoice($this, $ctx, $sj)->due_date->toDateString())->toBe('2027-02-03');
});

it('SO dari Penawaran bertempo khusus yang disetujui: faktur memakai tempo itu, cetakan ikut', function () {
    [$ctx, $so, $sj] = tempoSj($this, [function (array $ctx) {
        $q = Quotation::create(['quotation_number' => 'QO-TMP-1', 'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'date' => now(),
            'valid_until' => now()->addDays(30), 'currency_id' => $ctx['idr']->id, 'status' => 'approve', 'tempo_pembayaran' => 60, 'tempo_khusus' => true]);

        return ['quotation_id' => $q->id];
    }]);
    $inv = tempoInvoice($this, $ctx, $sj);

    expect($inv->due_date->toDateString())->toBe('2027-02-18')
        ->and(app(DocumentPrintBuilder::class)->invoice($inv->fresh())['terms'][0])->toContain('tempo 60 hari');
});

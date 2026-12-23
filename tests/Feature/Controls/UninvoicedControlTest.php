<?php

/**
 * Ko Handy 19 Des 2026: kontrol barang terkirim / diterima yang belum diinvoice.
 * Surat Jalan: tab "Belum diinvoice", kolom nomor_invoice di export, laporan owner. PO: tab "Belum diinvoice".
 */

use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\SuratJalan;
use App\Support\DataTransfer;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    stkSetStock($ctx['product'], $ctx['warehouse'], 50);

    $sj = [];
    foreach ([1, 2] as $n) {
        [$so, $soItem] = stkSaleOrder($ctx, 5);
        $do = stkDeliveryOrder($ctx, $so, $soItem, 5, 'approved');
        $this->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
            'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
            'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
        ])->assertSessionHasNoErrors();
        $sj[$n] = SuratJalan::latest('id')->firstOrFail();
    }
    $this->post(route('penjualan.invoices.store'), [
        'surat_jalan_ids' => [$sj[1]->id], 'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(), 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();

    $this->ctx = $ctx;
    $this->sj = $sj;
});

it('SJ terbit tanpa faktur aktif masuk "Belum diinvoice"; yang sudah difakturkan tidak', function () {
    $ids = SuratJalan::where('status', SuratJalan::STATUS_ISSUED)->invoiced(false)->pluck('id')->all();
    expect($ids)->toContain($this->sj[2]->id)->not->toContain($this->sj[1]->id)
        ->and($this->sj[1]->fresh()->isInvoiced())->toBeTrue();

    $this->get(route('penjualan.sj.index', ['tab' => 'belum_invoice']))->assertOk()
        ->assertSee($this->sj[2]->sj_number)->assertDontSee($this->sj[1]->sj_number)->assertSee('Belum diinvoice');

    $this->get(route('laporan.sj-belum-invoice.index'))->assertOk()
        ->assertSee($this->sj[2]->sj_number)->assertDontSee($this->sj[1]->sj_number);
    $this->get(route('laporan.sj-belum-invoice.excel'))->assertOk();

    // Faktur dibatalkan: SJ kembali belum diinvoice
    Invoice::query()->update(['status' => Invoice::STATUS_CANCELLED]);
    expect(SuratJalan::invoiced(false)->pluck('id')->all())->toContain($this->sj[1]->id);
});

it('export SJ punya kolom nomor_invoice: nomor faktur atau "Tidak ada nomor"', function () {
    $head = DataTransfer::headings('penjualan.sj');
    expect(end($head))->toBe('nomor_invoice');
    $inv = Invoice::latest('id')->value('invoice_number');
    expect($this->sj[1]->fresh()->invoiceNumbersLabel())->toBe($inv)
        ->and($this->sj[2]->fresh()->invoiceNumbersLabel())->toBe('Tidak ada nomor');
});

it('PO diterima tanpa faktur pembelian aktif masuk tab "Belum diinvoice"', function () {
    $po = PurchaseOrder::factory()->create(['status' => 'completed', 'cabang_id' => $this->ctx['cabang']->id]);
    expect(PurchaseOrder::uninvoiced()->pluck('id')->all())->toContain($po->id);

    $draft = PurchaseOrder::factory()->create(['status' => 'draft', 'cabang_id' => $this->ctx['cabang']->id]);
    expect(PurchaseOrder::uninvoiced()->pluck('id')->all())->not->toContain($draft->id);

    $this->get(route('pembelian.po.index', ['tab' => 'belum_invoice']))->assertOk()->assertSee($po->po_number);
});

<?php

/**
 * Ko Handy 16 Des 2026: cetak Invoice & Surat Jalan untuk printer dot matrix. Muat di A5 -> A5 landscape;
 * tidak muat -> A4 portrait; lebih panjang lagi -> beberapa halaman A4 yang seragam.
 */

use App\Models\ChartOfAccount;
use App\Models\DeliveryOrderItem;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\SuratJalan;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(10, 0));
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['kas'] = ChartOfAccount::firstOrCreate(['code' => '1111.01'], ['name' => 'Kas Kecil', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    ChartOfAccount::firstOrCreate(['code' => '2160.04'], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    ChartOfAccount::firstOrCreate(['code' => '9000.02'], ['name' => 'PEMBULATAN', 'type' => 'Expense', 'is_active' => true]);
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$saleOrder, $soItem] = stkSaleOrder($ctx, 10);
    $do = stkDeliveryOrder($ctx, $saleOrder, $soItem, 10, 'approved');

    $this->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();
    $this->post(route('penjualan.invoices.store'), [
        'surat_jalan_ids' => [SuratJalan::latest('id')->value('id')], 'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(), 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();

    $this->ctx = $ctx;
    $this->inv = Invoice::latest('id')->firstOrFail();
});

/** @return array{pages: int, sizes: array<int, string>} ukuran halaman dari MediaBox (pt, dibulatkan) */
function apPages(string $pdf): array
{
    preg_match_all('/\/MediaBox\s*\[\s*0\.?0*\s+0\.?0*\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf, $m, PREG_SET_ORDER);
    $sizes = array_values(array_unique(array_map(fn ($x) => round((float) $x[1]) . 'x' . round((float) $x[2]), $m)));
    preg_match_all('/\/Type\s*\/Page[^s]/', $pdf, $p);

    return ['pages' => count($p[0]), 'sizes' => $sizes];
}

function apAddRows(Invoice $invoice, int $count): void
{
    $base = $invoice->invoiceItem()->first();
    for ($i = 1; $i < $count; $i++) {
        $copy = $base->replicate();
        $copy->save();
    }
}

const AP_A5 = '595x420';
const AP_A4 = '595x842';

it('invoice dengan sedikit baris dicetak di 1 halaman A5 landscape', function () {
    $pdf = $this->get(route('penjualan.invoices.pdf', $this->inv->id))->assertOk()->getContent();
    expect(apPages($pdf))->toBe(['pages' => 1, 'sizes' => [AP_A5]]);
});

it('invoice yang tidak muat di A5 dicetak di A4 portrait', function () {
    apAddRows($this->inv, 14);
    $pdf = $this->get(route('penjualan.invoices.pdf', $this->inv->id))->assertOk()->getContent();
    expect(apPages($pdf))->toBe(['pages' => 1, 'sizes' => [AP_A4]]);
});

it('invoice yang melebihi 1 halaman A4 dicetak beberapa halaman A4 seragam', function () {
    apAddRows($this->inv, 70);
    $pdf = $this->get(route('penjualan.invoices.pdf', $this->inv->id))->assertOk()->getContent();
    $info = apPages($pdf);
    expect($info['pages'])->toBeGreaterThan(1)->and($info['sizes'])->toBe([AP_A4]);
});

it('surat jalan dengan sedikit baris dicetak di A5, yang panjang di A4 seragam', function () {
    $sj = SuratJalan::latest('id')->firstOrFail();
    $pdf = $this->get(route('penjualan.sj.pdf', $sj->id))->assertOk()->getContent();
    expect(apPages($pdf))->toBe(['pages' => 1, 'sizes' => [AP_A5]]);

    $base = DeliveryOrderItem::where('delivery_order_id', $sj->deliveryOrder()->first()->id)->firstOrFail();
    $row = collect($base->getAttributes())->except('id')->all();
    \Illuminate\Support\Facades\DB::table($base->getTable())->insert(array_fill(0, 59, $row));
    $pdf = $this->get(route('penjualan.sj.pdf', $sj->id))->assertOk()->getContent();
    $info = apPages($pdf);
    expect($info['pages'])->toBeGreaterThan(1)->and($info['sizes'])->toBe([AP_A4]);
});


it('syarat invoice: tempo mengikuti termin kredit customer', function () {
    $customer = $this->inv->customer;
    $customer->forceFill(['tempo_kredit' => 45])->save();
    $doc = app(\App\Services\DocumentPrintBuilder::class)->invoice($this->inv->fresh());
    expect($doc['terms'][0])->toContain('tempo 45 hari');
});

it('Cetak Tanpa PPN: DPP, DPP Nilai Lain dan PPN tidak dicetak, harga & total sudah termasuk pajak (Ko Handy 21 Des 2026)', function () {
    if (! trim((string) shell_exec('command -v pdftotext'))) {
        $this->markTestSkipped('pdftotext tidak tersedia');
    }
    $this->inv->update(['tipe_pajak' => 'Inklusif', 'ppn_rate' => 11]);
    $text = function (bool $inklusif) {
        $path = tempnam(sys_get_temp_dir(), 'inv') . '.pdf';
        file_put_contents($path, $this->get(route('penjualan.invoices.pdf', ['invoice' => $this->inv->id] + ($inklusif ? ['inklusif' => 1] : [])))->assertOk()->getContent());

        return (string) shell_exec('pdftotext -layout ' . escapeshellarg($path) . ' -');
    };
    $full = $text(false);
    $plain = $text(true);
    $total = \App\Support\LineAmounts::money((float) $this->inv->fresh()->total);

    expect($full)->toContain('Subtotal (DPP)')
        ->and($plain)->not->toContain('DPP')->not->toContain('PPN (12%')
        ->and($plain)->toContain($total);
    $this->get(route('penjualan.invoices.show', $this->inv->id))->assertSee('Cetak Tanpa PPN');
});

it('Sales Order & Penawaran (Ko Handy 27 Des 2026): pendek A5, panjang A4 rapat 1 halaman, tanda tangan atas nama perusahaan', function () {
    $ctx = $this->ctx;
    [$so, $soItem] = stkSaleOrder($ctx, 2, [], ['tipe_pajak' => 'inklusif', 'tax' => 11]);
    $short = apPages($this->get(route('pdf-stream', ['type' => 'sale-order', 'id' => $so->id]))->assertOk()->getContent());
    expect($short)->toBe(['pages' => 1, 'sizes' => [AP_A5]]);

    for ($i = 1; $i < 15; $i++) {
        $soItem->replicate()->save();
    }
    $res = $this->get(route('pdf-stream', ['type' => 'sale-order', 'id' => $so->id]))->assertOk()->getContent();
    @file_put_contents(sys_get_temp_dir().'/so-15.pdf', $res);
    expect(apPages($res))->toBe(['pages' => 1, 'sizes' => [AP_A4]]);

    $kop = app(\App\Services\DocumentPrintBuilder::class)->company($so->cabang, true);
    $html = view('pdf.sales-order', ['saleOrder' => $so->fresh(['customer', 'saleOrderItem.product.uom', 'cabang']), 'paper' => 'a4', 'inklusif' => false])->render();
    expect(substr_count($html, e($kop['name'])))->toBeGreaterThanOrEqual(2);   // kop + tanda tangan "Hormat kami"

    $q = \App\Models\Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'draft', 'created_by' => $ctx['user']->id]);
    \App\Models\QuotationItem::factory()->count(15)->create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id]);
    $qres = $this->get(route('pdf-stream', ['type' => 'quotation', 'id' => $q->id]))->assertOk()->getContent();
    @file_put_contents(sys_get_temp_dir().'/qo-15.pdf', $qres);
    expect(apPages($qres))->toBe(['pages' => 1, 'sizes' => [AP_A4]]);
});

it('Opsi cetak "tanpa diskon" (Ko Handy 28 Des 2026): kolom Disc hilang, harga satuan sudah dipotong diskon, total tetap', function () {
    $ctx = $this->ctx;
    [$so] = stkSaleOrder($ctx, 4, [], ['unit_price' => 10000, 'discount' => 10, 'tipe_pajak' => 'none', 'tax' => 0]);
    $so = $so->fresh(['customer', 'saleOrderItem.product.uom', 'cabang']);
    $full = view('pdf.sales-order', ['saleOrder' => $so, 'paper' => 'a4'])->render();
    $hidden = view('pdf.sales-order', ['saleOrder' => $so, 'paper' => 'a4', 'hideDisc' => true])->render();
    expect($full)->toContain('Disc (%)')->toContain('10.000,00')
        ->and($hidden)->not->toContain('Disc (%)')->toContain('9.000,00')->toContain('36.000,00');

    $q = \App\Models\Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'draft', 'created_by' => $ctx['user']->id]);
    \App\Models\QuotationItem::factory()->create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id, 'quantity' => 4, 'unit_price' => 10000, 'discount' => 10, 'tax' => 0, 'tax_type' => 'None']);
    $qv = fn (array $o) => view('pdf.quotation', ['quotation' => $q->fresh(['customer', 'cabang', 'quotationItem.product.uom']), 'paper' => 'a4'] + $o)->render();
    expect($qv([]))->toContain('Disc (%)')
        ->and($qv(['hideDisc' => true]))->not->toContain('Disc (%)')->toContain('9.000,00')->toContain('36.000,00');

    // Kedua tombol cetak menerima pilihan itu; halaman detail menampilkan menunya.
    $pdf = $this->get(route('penjualan.quotations.pdf', [$q, 'tanpa_diskon' => 1, 'inklusif' => 1]))->assertOk()->getContent();
    @file_put_contents(sys_get_temp_dir().'/qo-nodisc.pdf', $pdf);
    expect(apPages($pdf))->toBe(['pages' => 1, 'sizes' => [AP_A5]]);
    $this->get(route('pdf-stream', ['type' => 'sale-order', 'id' => $so->id, 'tanpa_diskon' => 1]))->assertOk();
    $this->get(route('penjualan.so.show', $so))->assertOk()->assertSee('Tanpa kolom diskon');
    $this->get(route('penjualan.quotations.show', $q))->assertOk()->assertSee('Tanpa kolom diskon');
});

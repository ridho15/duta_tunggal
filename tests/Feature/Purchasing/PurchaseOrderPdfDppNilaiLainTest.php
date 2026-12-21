<?php

/**
 * Catatan Ko Handy 24 Nov 2026 (PO-20261124-0001): PO 10 × Rp20.000 PPN inklusif tampil Tax 11% & DPP 180.180,
 * padahal Faktur Pajak memakai 12% × DPP Nilai Lain 165.165. PDF PO kini disajikan seperti Faktur Pajak:
 * Harga Jual 180.180 → DPP Nilai Lain 165.165 → PPN 12% 19.820 → Grand Total 200.000 (nilai uang tidak berubah).
 */

it('PDF PO PPN inklusif 11%: Tax tampil 12%, Harga Jual 180.180, DPP Nilai Lain 165.165, PPN 19.820, total 200.000', function () {
    $ctx = purContext();
    [$po, $poItem] = purOrder($ctx, 10, 20000);
    $poItem->forceFill(['tax' => 11, 'tipe_pajak' => 'Inklusif'])->save();

    $html = view('pdf.purchase-order', ['purchaseOrder' => $po->fresh(['supplier', 'cabang', 'purchaseOrderItem.product.uom', 'purchaseOrderCurrency.currency'])])->render();
    $text = preg_replace('/\s+/', ' ', strip_tags($html));

    expect($text)->toContain('12,00%')->not->toContain('11,00%')
        ->toContain('Harga Jual (DPP)')->toContain('DPP Nilai Lain')
        ->toContain('180.180')->toContain('165.165')->toContain('19.820')
        ->toContain('PPN 12% × DPP Nilai Lain')
        ->toContain('Sub Total setelah diskon (termasuk PPN)')
        ->toContain('200.000');
});

it('PDF PO tanpa pajak: tidak menampilkan DPP Nilai Lain di ringkasan', function () {
    $ctx = purContext();
    [$po] = purOrder($ctx, 10, 20000);

    $html = view('pdf.purchase-order', ['purchaseOrder' => $po->fresh(['supplier', 'cabang', 'purchaseOrderItem.product.uom', 'purchaseOrderCurrency.currency'])])->render();

    expect($html)->not->toContain('DPP Nilai Lain (11/12');
});

it('layar detail PO menampilkan ringkasan pajak yang sama: Harga Jual, DPP Nilai Lain, PPN 12%', function () {
    $ctx = purContext();
    [$po, $poItem] = purOrder($ctx, 10, 20000);
    $poItem->forceFill(['tax' => 11, 'tipe_pajak' => 'Inklusif'])->save();

    $ctx['user']->assignRole(\Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']));   // harga beli hanya untuk PUR/FIN/Owner
    $this->actingAs($ctx['user'])->get(route('pembelian.po.show', $po))->assertOk()
        ->assertSee('Inklusif · 12%')
        ->assertSee('DPP Nilai Lain (11/12)')->assertSee('165.165')
        ->assertSee('PPN 12% × DPP Nilai Lain')->assertSee('19.820');
});

it('cetak PO memakai kertas adaptif: sedikit baris A5 landscape, banyak baris A4 berlanjut (Ko Handy 19 Des 2026)', function () {
    $ctx = purContext();
    [$po, $poItem] = purOrder($ctx, 10, 20000);
    $poItem->forceFill(['tax' => 11, 'tipe_pajak' => 'Inklusif'])->save();
    $load = fn () => $po->fresh(['supplier', 'cabang', 'warehouse', 'approvedBy', 'createdBy', 'purchaseOrderItem.product.uom', 'purchaseOrderItem.currency', 'purchaseOrderCurrency.currency']);

    $size = function ($pdf) {
        $canvas = $pdf->getDomPDF()->getCanvas();

        return [round($canvas->get_width()), round($canvas->get_height()), $canvas->get_page_count()];
    };
    expect($size(\App\Support\AdaptivePaper::render('pdf.purchase-order', ['purchaseOrder' => $load()])))->toBe([595.0, 420.0, 1]);

    for ($i = 0; $i < 40; $i++) {
        $poItem->replicate()->save();
    }
    [$w, $h, $pages] = $size(\App\Support\AdaptivePaper::render('pdf.purchase-order', ['purchaseOrder' => $load()]));
    expect([$w, $h])->toBe([595.0, 842.0])->and($pages)->toBeGreaterThan(1);
});

it('keterangan PO (opsional) ikut tercetak; tanpa keterangan baris tidak muncul (Ko Handy 21 Des 2026)', function () {
    $ctx = purContext();
    [$po] = purOrder($ctx, 10, 20000);
    $render = fn () => view('pdf.purchase-order', ['purchaseOrder' => $po->fresh(['supplier', 'cabang', 'purchaseOrderItem.product.uom', 'purchaseOrderCurrency.currency'])])->render();

    expect($render())->not->toContain('>Keterangan<');

    $po->forceFill(['note' => "Kirim pagi hari\nHubungi Bu Rosa"])->save();
    expect($render())->toContain('>Keterangan<')->toContain('Kirim pagi hari<br />')->toContain('Hubungi Bu Rosa');
});

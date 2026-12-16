<?php

/**
 * Pusat Laporan (Ko Handy 28 Nov 2026): Detail Penjualan, Stok Barang Terjual, Cetak Banyak Produk.
 */

use App\Models\SaleOrder;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function rcUser(array $ctx, string $role): User
{
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => ['all']]);
    $u->assignRole(Role::findByName($role));
    Access::flush();

    return $u;
}

beforeEach(function () {
    $this->ctx = stkContext();
    $this->owner = rcUser($this->ctx, 'Owner');

    // SO 8 pcs, DO 4 pcs terkirim, faktur 8 pcs @10.000 diskon 10%, retur 1 pcs
    [$this->so, $soItem] = stkSaleOrder($this->ctx, 8);
    $do = stkDeliveryOrder($this->ctx, $this->so, $soItem, 4);
    DB::table('delivery_orders')->where('id', $do->id)->update(['status' => 'sent']);

    $invoiceId = DB::table('invoices')->insertGetId([
        'invoice_number' => 'INV-RC-001', 'tax_invoice_number' => '010.000-26.00000001', 'from_model_type' => SaleOrder::class,
        'from_model_id' => $this->so->id, 'invoice_date' => '2026-11-20', 'due_date' => '2026-12-20', 'status' => 'unpaid',
        'cabang_id' => $this->ctx['cabang']->id, 'total' => 72000, 'subtotal' => 72000, 'tipe_pajak' => 'Non Pajak',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->itemId = DB::table('invoice_items')->insertGetId([
        'invoice_id' => $invoiceId, 'product_id' => $this->ctx['product']->id, 'quantity' => 8, 'price' => 10000, 'discount' => 10,
        'subtotal' => 72000, 'total' => 72000, 'tax_rate' => 0, 'tax_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $returnId = DB::table('customer_returns')->insertGetId([
        'return_number' => 'RTR-RC-1', 'invoice_id' => $invoiceId, 'return_date' => '2026-11-22', 'reason' => 'Rusak', 'status' => 'approved',
        'cabang_id' => $this->ctx['cabang']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customer_return_items')->insert([
        'customer_return_id' => $returnId, 'product_id' => $this->ctx['product']->id, 'invoice_item_id' => $this->itemId, 'quantity' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
});

it('Pusat Laporan menampilkan laporan sesuai akses peran', function () {
    $this->actingAs($this->owner)->get(route('laporan.pusat.index'))->assertOk()
        ->assertSee('Detail Penjualan')->assertSee('Stok Barang Terjual')->assertSee('Cetak Banyak Produk')
        ->assertSee('href="' . route('laporan.pusat.index') . '" class="', false);   // menu samping

    $this->actingAs(rcUser($this->ctx, 'Sales'))->get(route('laporan.pusat.index'))->assertOk()
        ->assertSee('Detail Penjualan')->assertDontSee('Cetak Banyak Produk');

    $this->actingAs(rcUser($this->ctx, 'Warehouse Staff'))->get(route('laporan.pusat.index'))->assertOk()
        ->assertSee('Stok Barang Terjual')->assertSee('Cetak Banyak Produk')->assertDontSee('Detail Penjualan');
});

it('Detail Penjualan: baris faktur, status kirim sebagian, retur, ringkasan', function () {
    $res = $this->actingAs($this->owner)->get(route('laporan.penjualan-detail.index', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))->assertOk();
    $res->assertSee('INV-RC-001')->assertSee($this->so->so_number)->assertSee('010.000-26.00000001')
        ->assertSee('Terkirim 4 dari 8')->assertSee('Rp 72.000')->assertSee('Rp 9.000');   // retur 1 x 9.000

    $this->get(route('laporan.penjualan-detail.index', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']))->assertOk()
        ->assertSee('Tidak ada penjualan pada periode');
    $this->get(route('laporan.penjualan-detail.index', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'q' => 'TIDAK-ADA']))
        ->assertOk()->assertDontSee('INV-RC-001');
    $this->get(route('laporan.penjualan-detail.pdf', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    $this->get(route('laporan.penjualan-detail.excel', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))->assertOk();

    $this->actingAs(rcUser($this->ctx, 'Sales'))->get(route('laporan.penjualan-detail.excel'))->assertForbidden();
});

it('Stok Barang Terjual: qty jual per gudang dibanding stok & minimum', function () {
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 3);
    DB::table('inventory_stocks')->where('product_id', $this->ctx['product']->id)->where('warehouse_id', $this->ctx['warehouse']->id)->update(['qty_min' => 5]);
    DB::table('stock_movements')->insert([
        'product_id' => $this->ctx['product']->id, 'warehouse_id' => $this->ctx['warehouse']->id, 'quantity' => 4, 'type' => 'sales',
        'date' => '2026-11-27', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Stok di gudang lain: gudang aktif tampil dengan qty-nya, gudang nonaktif tidak
    $other = \App\Models\Warehouse::factory()->create(['cabang_id' => $this->ctx['cabang']->id, 'kode' => 'GL-AKTIF', 'status' => 1]);
    $off = \App\Models\Warehouse::factory()->create(['cabang_id' => $this->ctx['cabang']->id, 'kode' => 'GL-MATI', 'status' => 0]);
    stkSetStock($this->ctx['product'], $other, 37);
    stkSetStock($this->ctx['product'], $off, 12);

    $this->actingAs($this->owner)->get(route('laporan.stok-terjual.index', ['date_from' => '2026-11-27']))->assertOk()
        ->assertSee($this->ctx['product']->sku)->assertSee('Di bawah minimum')->assertSee('Perlu restok')
        ->assertSee('Stok Gudang Lain')->assertSee('GL-AKTIF <b class="tabular-nums">37</b>', false)->assertDontSee('GL-MATI <b', false);
    $this->get(route('laporan.stok-terjual.excel', ['date_from' => '2026-11-27']))->assertOk();
    $this->get(route('laporan.stok-terjual.index', ['date_from' => '2026-11-26']))->assertOk()->assertSee('Tidak ada barang terjual');
    $this->get(route('laporan.stok-terjual.pdf', ['date_from' => '2026-11-27']))->assertOk();
});

it('Cetak Banyak Produk: rentang kode, qty kosong, nilai hanya untuk yang berhak', function () {
    $zero = stkProduct($this->ctx, ['sku' => 'ZZZ-0001', 'name' => 'Produk Kosong', 'cost_price' => 2000]);
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 6);
    stkSetStock($zero, $this->ctx['warehouse'], 0);

    $this->actingAs($this->owner)->get(route('laporan.cetak-produk.index'))->assertOk()
        ->assertSee($this->ctx['product']->sku)->assertDontSee('ZZZ-0001');
    $this->get(route('laporan.cetak-produk.index', ['include_zero' => 1, 'sku_from' => 'ZZZ']))->assertOk()
        ->assertSee('ZZZ-0001')->assertDontSee($this->ctx['product']->sku);
    // Rentang awalan: zzz s/d zzz (huruf kecil) mencakup ZZZ-0001
    $this->get(route('laporan.cetak-produk.index', ['include_zero' => 1, 'sku_from' => 'zzz', 'sku_to' => 'zzz']))->assertOk()
        ->assertSee('ZZZ-0001')->assertDontSee($this->ctx['product']->sku);
    $this->get(route('laporan.cetak-produk.index', ['with_value' => 1]))->assertOk()->assertSee('Nilai persediaan')->assertSee('Rp 30.000');
    $this->get(route('laporan.cetak-produk.pdf', ['with_value' => 1]))->assertOk();

    // Staf gudang: tidak punya "Lihat Nilai" → nilai tidak tampil walau diminta
    $staff = rcUser($this->ctx, 'Warehouse Staff');
    $this->actingAs($staff)->get(route('laporan.cetak-produk.index', ['with_value' => 1]))->assertOk()->assertDontSee('Nilai persediaan');
    $this->get(route('laporan.cetak-produk.excel'))->assertForbidden();
});

it('Cetak Banyak Produk: tampilan total semua gudang & per gudang berdampingan (matriks seperti V1)', function () {
    $second = \App\Models\Warehouse::factory()->create(['cabang_id' => $this->ctx['cabang']->id, 'kode' => 'MX-B', 'name' => 'Gudang Matriks B', 'status' => 1]);
    $only = stkProduct($this->ctx, ['sku' => 'MXONLY-01', 'name' => 'Produk Satu Gudang', 'cost_price' => 1000]);
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 6);
    stkSetStock($this->ctx['product'], $second, 4);
    stkSetStock($only, $second, 3);
    $code = $this->ctx['warehouse']->kode;
    $sku = $this->ctx['product']->sku;

    // Total: satu baris per produk, qty dijumlah semua gudang
    $total = $this->actingAs($this->owner)->get(route('laporan.cetak-produk.index', ['layout' => 'total']))->assertOk()
        ->assertSee('Qty semua gudang')->assertSee('2 gudang')->getContent();
    expect(substr_count($total, '>' . $sku . '<'))->toBe(1);
    expect(preg_match('/>\s*10\s*</', $total))->toBe(1);

    // Matriks: kolom per gudang + Total; sel gudang tanpa stok tampil 0
    $matrix = $this->get(route('laporan.cetak-produk.index', ['layout' => 'matriks']))->assertOk()
        ->assertSee('MX-B')->assertSee($code)->assertSee('Gudang Matriks B')->getContent();
    expect(substr_count($matrix, '>' . $sku . '<'))->toBe(1);
    expect(preg_match('/MXONLY-01.*?>\s*0\s*<\/td>.*?>\s*3\s*<\/td>.*?>\s*3\s*<\/td>/s', $matrix))->toBe(1);

    $this->get(route('laporan.cetak-produk.pdf', ['layout' => 'matriks']))->assertOk();
    $this->get(route('laporan.cetak-produk.pdf', ['layout' => 'total']))->assertOk();
    $this->get(route('laporan.cetak-produk.excel', ['layout' => 'matriks']))->assertOk();
    $this->get(route('laporan.cetak-produk.index', ['layout' => 'acak']))->assertSessionHasErrors('layout');
});

it('faktur dari Surat Jalan (layar Blade) ikut di Detail Penjualan & Laporan Penjualan, lengkap dengan SO & customer', function () {
    $do = \App\Models\DeliveryOrder::query()->whereHas('salesOrders', fn ($q) => $q->whereKey($this->so->id))->firstOrFail();
    $sj = \App\Models\SuratJalan::create([
        'sj_number' => 'SJ-RC-1', 'issued_at' => now(), 'status' => \App\Models\SuratJalan::STATUS_ISSUED,
        'created_by' => $this->owner->id, 'cabang_id' => $this->ctx['cabang']->id,
    ]);
    $sj->deliveryOrder()->sync([$do->id]);
    $inv = \App\Models\Invoice::withoutEvents(fn () => \App\Models\Invoice::create([
        'invoice_number' => 'INV-SJ-777', 'from_model_type' => \App\Models\SuratJalan::class, 'from_model_id' => $sj->id,
        'surat_jalan_ids' => [$sj->id], 'invoice_date' => '2026-11-21', 'due_date' => '2026-12-21', 'status' => 'sent',
        'cabang_id' => $this->ctx['cabang']->id, 'subtotal' => 20000, 'total' => 20000, 'tipe_pajak' => 'None',
    ]));
    expect($inv->resolveSaleOrderId())->toBe($this->so->id);   // SJ → DO → SO
    $inv->forceFill(['sale_order_id' => $inv->resolveSaleOrderId()])->saveQuietly();
    DB::table('invoice_items')->insert([
        'invoice_id' => $inv->id, 'product_id' => $this->ctx['product']->id, 'quantity' => 2, 'price' => 10000, 'discount' => 0,
        'subtotal' => 20000, 'total' => 20000, 'tax_rate' => 0, 'tax_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($this->owner)->get(route('laporan.penjualan-detail.index', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))
        ->assertOk()->assertSee('INV-SJ-777')->assertSee('INV-RC-001');
    $this->get(route('laporan.penjualan-detail.index', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'customer_id' => $this->ctx['customer']->id]))
        ->assertOk()->assertSee('INV-SJ-777');

    $rows = app(\App\Services\Reports\SalesReportService::class)->invoiceQuery(['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])->get();
    expect($rows->pluck('invoice_number')->all())->toContain('INV-SJ-777');
    $row = app(\App\Services\Reports\SalesReportService::class)->invoiceRow($rows->firstWhere('invoice_number', 'INV-SJ-777'));
    expect($row['so_number'])->toBe($this->so->so_number)->and($row['customer_name'])->toBe($this->ctx['customer']->name);
});

it('Detail Pembelian: baris per barang PO dengan supplier, status terima, filter supplier; PO draft tidak dihitung', function () {
    $sup = \App\Models\Supplier::factory()->create(['perusahaan' => 'PT Pemasok Satu', 'code' => 'SUP-RC1']);
    $other = \App\Models\Supplier::factory()->create(['perusahaan' => 'PT Pemasok Dua', 'code' => 'SUP-RC2']);
    $po = fn ($s, $no, $status) => DB::table('purchase_orders')->insertGetId([
        'supplier_id' => $s->id, 'cabang_id' => $this->ctx['cabang']->id, 'po_number' => $no, 'order_date' => now()->toDateString(),
        'status' => $status, 'total_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $item = fn ($poId, $qty, $price) => DB::table('purchase_order_items')->insertGetId([
        'purchase_order_id' => $poId, 'product_id' => $this->ctx['product']->id, 'quantity' => $qty, 'unit_price' => $price, 'discount' => 0, 'tax' => 0,
        'tipe_pajak' => 'Non Pajak', 'currency_id' => $this->ctx['idr']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $itemA = $item($po($sup, 'PO-RC-A', 'approved'), 10, 5000);
    $item($po($other, 'PO-RC-B', 'completed'), 3, 2000);
    $item($po($sup, 'PO-RC-DRAFT', 'draft'), 99, 1000);
    $receiptId = DB::table('purchase_receipts')->insertGetId(['receipt_number' => 'RN-RC-1', 'purchase_order_id' => DB::table('purchase_order_items')->where('id', $itemA)->value('purchase_order_id'),
        'receipt_date' => now(), 'received_by' => $this->owner->id, 'currency_id' => $this->ctx['idr']->id, 'status' => 'completed', 'cabang_id' => $this->ctx['cabang']->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('purchase_receipt_items')->insert(['purchase_receipt_id' => $receiptId, 'purchase_order_item_id' => $itemA, 'product_id' => $this->ctx['product']->id,
        'qty_received' => 4, 'qty_accepted' => 4, 'qty_rejected' => 0, 'warehouse_id' => $this->ctx['warehouse']->id, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($this->owner)->get(route('laporan.pusat.index'))->assertSee('Detail Pembelian');
    $this->get(route('laporan.pembelian-detail.index'))->assertOk()
        ->assertSee('PO-RC-A')->assertSee('PO-RC-B')->assertDontSee('PO-RC-DRAFT')
        ->assertSee('Diterima 4 dari 10')->assertSee('Rp 56.000');
    $this->get(route('laporan.pembelian-detail.index', ['supplier_id' => $sup->id]))->assertOk()
        ->assertSee('PO-RC-A')->assertDontSee('PO-RC-B')->assertSee('PT Pemasok Satu');
    $this->getJson(route('laporan.pembelian-detail.suppliers', ['q' => 'Dua']))->assertOk()->assertJsonPath('results.0.label', 'PT Pemasok Dua');
    $this->get(route('laporan.pembelian-detail.pdf'))->assertOk();
    $this->get(route('laporan.pembelian-detail.excel'))->assertOk();

    // GRN berstatus draft atau sudah dihapus (soft delete) tidak boleh dihitung diterima.
    $itemDraftGrn = $item($po($sup, 'PO-RC-DRAFT-GRN', 'approved'), 5, 1000);
    $draftReceiptId = DB::table('purchase_receipts')->insertGetId([
        'receipt_number' => 'RN-RC-DRAFT', 'purchase_order_id' => DB::table('purchase_order_items')->where('id', $itemDraftGrn)->value('purchase_order_id'),
        'receipt_date' => now(), 'received_by' => $this->owner->id, 'currency_id' => $this->ctx['idr']->id, 'status' => 'draft', 'cabang_id' => $this->ctx['cabang']->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('purchase_receipt_items')->insert(['purchase_receipt_id' => $draftReceiptId, 'purchase_order_item_id' => $itemDraftGrn, 'product_id' => $this->ctx['product']->id,
        'qty_received' => 5, 'qty_accepted' => 5, 'qty_rejected' => 0, 'warehouse_id' => $this->ctx['warehouse']->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    $deletedReceiptId = DB::table('purchase_receipts')->insertGetId([
        'receipt_number' => 'RN-RC-DEL', 'purchase_order_id' => DB::table('purchase_order_items')->where('id', $itemDraftGrn)->value('purchase_order_id'),
        'receipt_date' => now(), 'received_by' => $this->owner->id, 'currency_id' => $this->ctx['idr']->id, 'status' => 'completed', 'cabang_id' => $this->ctx['cabang']->id, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now(),
    ]);
    DB::table('purchase_receipt_items')->insert(['purchase_receipt_id' => $deletedReceiptId, 'purchase_order_item_id' => $itemDraftGrn, 'product_id' => $this->ctx['product']->id,
        'qty_received' => 5, 'qty_accepted' => 5, 'qty_rejected' => 0, 'warehouse_id' => $this->ctx['warehouse']->id, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);

    $report = app(\App\Services\Reports\Center\PurchaseDetailReport::class);
    $rows = $report->rows($report->query(['date_from' => now()->toDateString(), 'date_to' => now()->toDateString(), 'q' => 'PO-RC-DRAFT-GRN'], $this->owner)->get());
    expect($rows[0]['receipt']['key'])->toBe('none');
});

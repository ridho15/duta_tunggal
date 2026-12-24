<?php

/**
 * Regresi temuan audit 24 Des 2026 (pembelian & stok) yang belum diperbaiki di commit audit:
 * harga faktur per baris GRN, void GRN (stok minus, HPP, kunci periode), kunci approve retur,
 * sisa retur vs qty ditolak QC, baris GRN harus milik PO, dan ringkasan Laporan Pembelian di SQL.
 */

use App\Exceptions\ClosedPeriodException;
use App\Models\AccountingPeriod;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockMovement;
use App\Services\PurchaseInvoiceAccountingService;
use App\Services\PurchaseReceiptService;
use App\Services\PurchaseReturnService;
use App\Services\Reports\PurchaseReportService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toStartWith('duta_tunggal_test');
});

/** Stok awal lewat gerakan stok (bukan isi langsung), supaya sinkron ulang stok dari gerakan tetap benar. */
function apdOpeningStock(array $ctx, float $qty): void
{
    StockMovement::create([
        'product_id' => $ctx['product']->id, 'warehouse_id' => $ctx['warehouse']->id, 'quantity' => $qty, 'value' => 0,
        'type' => 'adjustment_in', 'date' => now()->subDay()->toDateString(), 'notes' => 'Stok awal tes',
    ]);
}

/** GRN 10 pcs yang sudah diposting ke stok & jurnal. */
function apdPostedReceipt(array $ctx, float $poPrice): array
{
    [$po] = purOrder($ctx, 10, $poPrice);
    [$receipt, $item] = purReceipt($ctx, $po, 10);
    expect(app(PurchaseReceiptService::class)->postItemInventoryAfterQC($item)['status'])->toBe('posted');

    return [$receipt->fresh(), $item->fresh()];
}

it('faktur pembelian: harga dicocokkan per baris GRN, bukan per produk', function () {
    $ctx = purContext();
    [$po, $poItem1] = purOrder($ctx, 5, 10000);
    $poItem2 = PurchaseOrderItem::create([
        'purchase_order_id' => $po->id, 'product_id' => $ctx['product']->id, 'quantity' => 5, 'unit_price' => 12000,
        'currency_id' => $ctx['idr']->id, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => 'Non Pajak',
    ]);
    [$receipt, $rItem1] = purReceipt($ctx, $po, 5);
    $rItem2 = PurchaseReceiptItem::create([
        'purchase_receipt_id' => $receipt->id, 'purchase_order_item_id' => $poItem2->id, 'product_id' => $ctx['product']->id,
        'qty_received' => 5, 'qty_accepted' => 5, 'qty_rejected' => 0, 'warehouse_id' => $ctx['warehouse']->id, 'status' => 'completed',
    ]);

    $service = app(PurchaseInvoiceAccountingService::class);
    $normalized = $service->normalizeFormData([
        'purchase_receipts' => [$receipt->id],
        // Urutan kiriman dibalik: pencocokan harus lewat purchase_receipt_item_id, bukan posisi atau product_id.
        'invoiceItem' => [
            ['purchase_receipt_item_id' => $rItem2->id, 'product_id' => $ctx['product']->id, 'quantity' => 5, 'price' => 12000],
            ['purchase_receipt_item_id' => $rItem1->id, 'product_id' => $ctx['product']->id, 'quantity' => 5, 'price' => 10000],
        ],
    ]);

    $prices = collect($normalized['invoiceItem'])->pluck('price', 'purchase_receipt_item_id')->map(fn ($p) => (float) $p);
    expect($prices->get($rItem1->id))->toBe(10000.0)
        ->and($prices->get($rItem2->id))->toBe(12000.0)
        ->and((float) $normalized['price_variance_amount'])->toBe(0.0)
        ->and((float) $normalized['subtotal'])->toBe(110000.0);

    // Payload lama tanpa purchase_receipt_item_id tetap diterima (cocok per product_id).
    $legacy = $service->normalizeFormData([
        'purchase_receipts' => [$receipt->id],
        'invoiceItem' => [['product_id' => $ctx['product']->id, 'quantity' => 5, 'price' => 10000]],
    ]);
    expect($legacy['invoiceItem'])->toHaveCount(2);
});

it('void GRN ditolak bila stok bebas di gudang tidak cukup untuk menarik barang', function () {
    $ctx = purContext();
    [$receipt, $item] = apdPostedReceipt($ctx, 50000);
    InventoryStock::where('product_id', $ctx['product']->id)->where('warehouse_id', $ctx['warehouse']->id)->update(['qty_reserved' => 4]);

    expect(fn () => app(PurchaseReceiptService::class)->voidPurchaseReceipt($receipt, 'Salah input penerimaan'))
        ->toThrow(ValidationException::class, 'stok bebas');

    expect(PurchaseReceipt::find($receipt->id)->status)->not->toBe('cancelled')
        ->and(StockMovement::where('from_model_type', PurchaseReceiptItem::class)->where('from_model_id', $item->id)->count())->toBe(1);
});

it('void GRN mengembalikan HPP rata-rata ke nilai sebelum penerimaan', function () {
    $ctx = purContext();
    $ctx['product']->forceFill(['cost_price' => 8000])->saveQuietly();
    apdOpeningStock($ctx, 10);
    [$receipt] = apdPostedReceipt($ctx, 10000);
    expect((float) Product::find($ctx['product']->id)->cost_price)->toBe(9000.0);

    app(PurchaseReceiptService::class)->voidPurchaseReceipt($receipt, 'Salah input penerimaan');

    expect((float) Product::find($ctx['product']->id)->cost_price)->toBe(8000.0)
        ->and(stkStock($ctx['product'], $ctx['warehouse'])['available'])->toBe(10.0)
        ->and(PurchaseReceipt::find($receipt->id)->status)->toBe('cancelled');

    // Klik ganda: void kedua ditolak, HPP & stok tidak dibalik lagi.
    expect(fn () => app(PurchaseReceiptService::class)->voidPurchaseReceipt($receipt, 'Klik dua kali'))
        ->toThrow(ValidationException::class, 'sudah dibatalkan');
    expect((float) Product::find($ctx['product']->id)->cost_price)->toBe(8000.0);
});

it('void GRN tidak menghapus jurnal di periode yang sudah ditutup', function () {
    $ctx = purContext();
    [$receipt, $item] = apdPostedReceipt($ctx, 50000);
    $journals = JournalEntry::where('source_type', PurchaseReceiptItem::class)->where('source_id', $item->id)->count();
    expect($journals)->toBeGreaterThan(0);

    AccountingPeriod::create([
        'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
        'status' => 'closed', 'closed_by' => $ctx['user']->id, 'closed_at' => now(), 'cabang_id' => null,
    ]);

    expect(fn () => app(PurchaseReceiptService::class)->voidPurchaseReceipt($receipt, 'Salah input penerimaan'))
        ->toThrow(ClosedPeriodException::class);
    expect(JournalEntry::where('source_type', PurchaseReceiptItem::class)->where('source_id', $item->id)->count())->toBe($journals);
});

it('approve retur pembelian dua kali (klik ganda) hanya memotong stok sekali', function () {
    $ctx = purContext();
    [$po] = purOrder($ctx, 10, 50000);
    [$receipt, $receiptItem] = purReceipt($ctx, $po, 10);
    app(PurchaseReceiptService::class)->postPurchaseReceipt($receipt->fresh());
    $stockBefore = stkStock($ctx['product'], $ctx['warehouse'])['available'];

    $return = PurchaseReturn::create(['purchase_receipt_id' => $receipt->id, 'return_date' => now()->toDateString(), 'nota_retur' => 'NR-APD-1',
        'created_by' => $ctx['user']->id, 'status' => 'pending_approval', 'cabang_id' => $ctx['cabang']->id]);
    PurchaseReturnItem::create(['purchase_return_id' => $return->id, 'purchase_receipt_item_id' => $receiptItem->id, 'product_id' => $ctx['product']->id,
        'qty_returned' => 2, 'unit_price' => 50000, 'reason' => 'Rusak']);

    // Dua request membawa model yang sama-sama masih "pending_approval".
    $first = PurchaseReturn::find($return->id);
    $second = PurchaseReturn::find($return->id);
    app(PurchaseReturnService::class)->approve($first);

    expect(fn () => app(PurchaseReturnService::class)->approve($second))->toThrow(Exception::class, 'Status saat ini: approved');
    expect(stkStock($ctx['product'], $ctx['warehouse'])['available'])->toBe($stockBefore - 2)
        ->and(StockMovement::where('type', 'purchase_return')->where('product_id', $ctx['product']->id)->count()
            + StockMovement::where('type', 'purchase_return_out')->where('product_id', $ctx['product']->id)->count())->toBe(1);
});

it('qty ditolak QC tidak mengurangi sisa qty yang masih bisa diretur', function () {
    $ctx = purContext();
    [$po] = purOrder($ctx, 10, 50000);
    [$receipt, $receiptItem] = purReceipt($ctx, $po, 10);
    $receiptItem->forceFill(['qty_accepted' => 8, 'qty_rejected' => 2, 'reason_rejected' => 'Penyok'])->saveQuietly();

    // Retur QC otomatis untuk 2 pcs yang ditolak saat penerimaan.
    $qcReturn = PurchaseReturn::create(['purchase_receipt_id' => $receipt->id, 'failed_qc_action' => PurchaseReturn::QC_ACTION_RETURN_SUPPLIER,
        'return_date' => now()->toDateString(), 'nota_retur' => 'NR-APD-QC', 'created_by' => $ctx['user']->id, 'status' => 'draft', 'cabang_id' => $ctx['cabang']->id]);
    PurchaseReturnItem::create(['purchase_return_id' => $qcReturn->id, 'purchase_receipt_item_id' => $receiptItem->id, 'product_id' => $ctx['product']->id,
        'qty_returned' => 2, 'unit_price' => 50000, 'reason' => 'Ditolak QC']);

    expect(app(PurchaseReturnService::class)->returnedQuantityForReceiptItem($receiptItem->id))->toBe(0.0);

    $json = $this->actingAs($ctx['user'])->getJson(route('pembelian.returns.receipt-items', $receipt))->assertOk()->json();
    $line = collect($json['items'] ?? $json['data']['items'] ?? [])->firstWhere('purchase_receipt_item_id', $receiptItem->id);
    expect((float) $line['max_returnable'])->toBe(8.0);

    // Retur gudang yang sudah ada tetap mengurangi sisa.
    $warehouseReturn = PurchaseReturn::create(['purchase_receipt_id' => $receipt->id, 'return_date' => now()->toDateString(), 'nota_retur' => 'NR-APD-GD',
        'created_by' => $ctx['user']->id, 'status' => 'draft', 'cabang_id' => $ctx['cabang']->id]);
    PurchaseReturnItem::create(['purchase_return_id' => $warehouseReturn->id, 'purchase_receipt_item_id' => $receiptItem->id, 'product_id' => $ctx['product']->id,
        'qty_returned' => 3, 'unit_price' => 50000, 'reason' => 'Rusak']);
    expect(app(PurchaseReturnService::class)->returnedQuantityForReceiptItem($receiptItem->id))->toBe(3.0);
});

it('GRN menolak baris yang bukan milik PO, produk yang tidak sama, dan total qty di atas sisa PO', function () {
    $ctx = purContext();
    [$po, $poItem] = purOrder($ctx, 10, 50000);
    [$otherPo, $otherPoItem] = purOrder($ctx, 10, 50000);
    $otherProduct = Product::factory()->create(['sku' => 'APD-OTHER-' . uniqid(), 'uom_id' => $ctx['uom']->id]);

    $payload = fn (array $items) => [
        'purchase_order_id' => $po->id, 'receipt_date' => now()->toDateString(), 'received_by' => $ctx['user']->id,
        'action' => 'save_draft', 'items' => $items,
    ];
    $line = fn (int $poItemId, int $productId, float $qty) => [
        'purchase_order_item_id' => $poItemId, 'product_id' => $productId, 'warehouse_id' => $ctx['warehouse']->id,
        'qty_received' => $qty, 'qty_accepted' => $qty, 'qty_rejected' => 0,
    ];

    $this->actingAs($ctx['user'])->post(route('gudang.penerimaan.store'), $payload([$line($otherPoItem->id, $ctx['product']->id, 2)]))
        ->assertSessionHasErrors(['items.0.purchase_order_item_id']);
    $this->actingAs($ctx['user'])->post(route('gudang.penerimaan.store'), $payload([$line($poItem->id, $otherProduct->id, 2)]))
        ->assertSessionHasErrors(['items.0.product_id']);
    // Tiap baris di bawah sisa (6 ≤ 10), tetapi totalnya 12 > 10.
    $this->actingAs($ctx['user'])->post(route('gudang.penerimaan.store'), $payload([$line($poItem->id, $ctx['product']->id, 6), $line($poItem->id, $ctx['product']->id, 6)]))
        ->assertSessionHasErrors(['items.0.qty_received']);

    expect(PurchaseReceipt::where('purchase_order_id', $po->id)->count())->toBe(0);

    $this->actingAs($ctx['user'])->post(route('gudang.penerimaan.store'), $payload([$line($poItem->id, $ctx['product']->id, 10)]))
        ->assertSessionHasNoErrors();
    expect(PurchaseReceipt::where('purchase_order_id', $po->id)->count())->toBe(1);
});

it('ringkasan Laporan Pembelian dihitung di SQL dan sama dengan hitungan koleksi', function () {
    $ctx = purContext();
    purOrder($ctx, 10, 50000);
    purOrder($ctx, 4, 25000, ['status' => 'completed']);
    purOrder($ctx, 7, 10000, ['status' => 'draft']);
    purOrder($ctx, 3, 10000, ['status' => 'cancelled']);

    $service = app(PurchaseReportService::class);
    $filters = ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->toDateString()];
    $fromSql = $service->summaryFromQuery($service->query($filters, $ctx['user']));
    $fromCollection = $service->summary($service->query($filters, $ctx['user'])->get());

    expect($fromSql['total_orders'])->toBe(2)
        ->and($fromSql['total_amount'])->toBe(600000.0)
        ->and($fromSql['total_quantity'])->toBe(14.0)
        ->and($fromSql['unique_products'])->toBe(1)
        ->and($fromSql['status_counts']['draft'])->toBe(1)
        ->and($fromSql['status_counts']['cancelled'])->toBe(1)
        ->and($fromSql)->toEqual($fromCollection);

    $this->actingAs($ctx['user'])->get(route('pembelian.laporan.index', $filters))->assertOk()->assertSee('600.000');
});

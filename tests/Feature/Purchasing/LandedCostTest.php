<?php

/**
 * Biaya Landed Cost (Ko Handy 29 Nov 2026, SKETCH_PEMBELIAN):
 * serap proporsional nilai → per qty; porsi terjual ke HPP Penjualan; PPN ke PPN Masukan; hutang vendor = biaya + PPN;
 * PPh 23 dipotong saat bayar; baris non-HPP ke akun beban; kurs = kurs transaksi barang.
 */

use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LandedCost;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCurrency;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use App\Models\VendorPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->ctx = stkContext();
    $coa = fn (string $code, string $name, string $type) => ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_active' => true, 'opening_balance' => 0]);
    $this->ap = $coa('2110', 'Hutang Dagang', 'Liability');
    $this->ppnIn = $coa('1170.06', 'PPN Masukan', 'Asset');
    $this->pph23 = $coa('2120.02', 'Hutang PPh 23', 'Liability');
    $this->asuransi = $coa('6200.11', 'Biaya Asuransi Pengiriman', 'Expense');
    $this->kas = ChartOfAccount::where('code', '1112.01')->first();

    $this->supplier = Supplier::factory()->create(['perusahaan' => 'PT Barang Utama']);
    $this->trucking = Supplier::factory()->create(['perusahaan' => 'CV Trucking Pihak Ketiga']);
    $this->a = $this->ctx['product']->fresh();
    $this->a->forceFill(['cost_price' => 1000])->saveQuietly();
    $this->b = stkProduct($this->ctx, ['name' => 'Barang B', 'cost_price' => 4000]);

    $this->usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'Dollar', 'symbol' => '$', 'to_rupiah' => 15000]);
    $po = PurchaseOrder::withoutEvents(fn () => PurchaseOrder::factory()->create(['supplier_id' => $this->supplier->id, 'cabang_id' => $this->ctx['cabang']->id]));
    PurchaseOrderCurrency::create(['purchase_order_id' => $po->id, 'currency_id' => $this->ctx['idr']->id, 'nominal' => 1]);
    PurchaseOrderCurrency::create(['purchase_order_id' => $po->id, 'currency_id' => $this->usd->id, 'nominal' => 16000]);
    $this->receipt = PurchaseReceipt::withoutEvents(fn () => PurchaseReceipt::create([
        'receipt_number' => 'GR-LC-' . uniqid(), 'receipt_date' => now()->subDays(5), 'received_by' => $this->ctx['user']->id, 'status' => 'completed',
        'cabang_id' => $this->ctx['cabang']->id, 'currency_id' => $this->ctx['idr']->id, 'purchase_order_id' => $po->id,
    ]));
    foreach ([[$this->a, 1000, 1000], [$this->b, 500, 4000]] as [$p, $qty, $price]) {
        $poi = PurchaseOrderItem::withoutEvents(fn () => PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $p->id, 'quantity' => $qty, 'unit_price' => $price, 'discount' => 0, 'tax' => 0,
            'tipe_pajak' => 'Non Pajak', 'currency_id' => $this->ctx['idr']->id,
        ]));
        PurchaseReceiptItem::withoutEvents(fn () => PurchaseReceiptItem::create([
            'purchase_receipt_id' => $this->receipt->id, 'product_id' => $p->id, 'purchase_order_item_id' => $poi->id, 'qty_received' => $qty,
            'qty_accepted' => $qty, 'qty_rejected' => 0, 'warehouse_id' => $this->ctx['warehouse']->id, 'status' => 'completed',
        ]));
    }
    // A: seluruh 1.000 pcs masih di stok; B: tinggal 200 dari 500 (300 sudah terjual)
    stkSetStock($this->a, $this->ctx['warehouse'], 1000);
    stkSetStock($this->b, $this->ctx['warehouse'], 200);
});

function lcPayload(array $extra = []): array
{
    return array_merge([
        'purchase_receipt_id' => test()->receipt->id, 'supplier_id' => test()->trucking->id, 'currency_id' => test()->ctx['idr']->id,
        'cost_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'supplier_ref' => 'TRK-778',
        'lines' => [
            ['description' => 'Trucking Priok - gudang', 'amount' => 300000, 'ppn_amount' => 33000, 'masuk_hpp' => 1],
            ['description' => 'Asuransi pengiriman', 'amount' => 50000, 'ppn_amount' => 0, 'masuk_hpp' => 0, 'expense_coa_id' => test()->asuransi->id],
        ],
    ], $extra);
}

it('serap biaya proporsional nilai lalu per qty; averaging: semua ke stok tersisa, penjualan lama tidak diubah; hutang = biaya + PPN', function () {
    $this->get(route('pembelian.landed-costs.create'))->assertOk();
    $this->get(route('pembelian.landed-costs.receipt-search', ['q' => 'GR-LC']))->assertOk()->assertJsonPath('results.0.id', (string) $this->receipt->id);
    $this->get(route('pembelian.landed-costs.create', ['receipt_id' => $this->receipt->id]))->assertOk()->assertSee('Barang B')->assertSee('33,33%');

    $this->post(route('pembelian.landed-costs.store'), lcPayload())->assertRedirect()->assertSessionHasNoErrors();
    $cost = LandedCost::sole();
    expect($cost->status)->toBe('draft')->and($cost->total_idr)->toBe(383000.0)->and($cost->hpp_total_idr)->toBe(300000.0);
    $this->get(route('pembelian.landed-costs.show', $cost))->assertOk()->assertSee('pratinjau');

    $this->post(route('pembelian.landed-costs.post', $cost))->assertRedirect()->assertSessionMissing('error');
    $cost->refresh();
    expect($cost->status)->toBe('posted');

    // nilai A 1.000.000 (33,33%) → 100.000 = Rp100/pcs; B 2.000.000 (66,67%) → 200.000 = Rp400/pcs
    $alloc = $cost->allocations->keyBy('product_id');
    expect($alloc[$this->a->id]->absorbed_idr)->toBe(100000.0)->and($alloc[$this->a->id]->per_unit_idr)->toBe(100.0)
        ->and($alloc[$this->b->id]->absorbed_idr)->toBe(200000.0)->and($alloc[$this->b->id]->per_unit_idr)->toBe(400.0)
        ->and($alloc[$this->b->id]->stock_idr)->toBe(200000.0)->and($alloc[$this->b->id]->sold_idr)->toBe(0.0);
    // Averaging (Ko Handy 1 Des 2026): seluruh biaya ke stok tersisa, 300 pcs B yang sudah laku tidak diubah
    // HPP rata-rata: A (1000×1000 + 100.000)/1000 = 1.100; B (200×4000 + 200.000)/200 = 5.000
    expect((float) $this->a->fresh()->cost_price)->toBe(1100.0)->and((float) $this->b->fresh()->cost_price)->toBe(5000.0);

    $je = JournalEntry::where('source_type', LandedCost::class)->where('source_id', $cost->id)->get();
    $by = fn ($coaId, $side) => (float) $je->where('coa_id', $coaId)->sum($side);
    expect($by($this->a->inventory_coa_id, 'debit'))->toBe(300000.0)
        ->and($by($this->a->cogs_coa_id, 'debit'))->toBe(0.0)
        ->and($by($this->asuransi->id, 'debit'))->toBe(50000.0)
        ->and($by($this->ppnIn->id, 'debit'))->toBe(33000.0)
        ->and($by($this->ap->id, 'credit'))->toBe(383000.0)
        ->and(round((float) $je->sum('debit'), 2))->toBe(round((float) $je->sum('credit'), 2));

    // Hutang ke vendor pihak ke-3, bisa dibayar di Pembayaran Hutang dengan potongan PPh 23 (2% × 300.000)
    $inv = Invoice::findOrFail($cost->invoice_id);
    expect($inv->supplier_id)->toBe($this->trucking->id)->and((float) AccountPayable::where('invoice_id', $inv->id)->value('remaining'))->toBe(383000.0);
    $this->get(route('pembelian.payments.supplier-invoices', $this->trucking))->assertOk()->assertJsonPath('invoices.0.id', $inv->id);
    $this->post(route('pembelian.payments.store'), [
        'action' => 'save_and_post', 'supplier_id' => $this->trucking->id, 'cabang_id' => $this->ctx['cabang']->id, 'payment_date' => now()->toDateString(),
        'payment_method' => 'Cash', 'coa_id' => $this->kas->id, 'selected_invoices' => [$inv->id], 'allocations' => [$inv->id => 383000], 'pph23' => [$inv->id => 6000],
    ])->assertRedirect()->assertSessionMissing('error');
    $pay = VendorPayment::sole();
    expect((float) AccountPayable::where('invoice_id', $inv->id)->value('remaining'))->toBe(0.0)
        ->and((float) $pay->journalEntries()->where('coa_id', $this->kas->id)->sum('credit'))->toBe(377000.0)
        ->and((float) $pay->journalEntries()->where('coa_id', $this->pph23->id)->sum('credit'))->toBe(6000.0);

    // Sudah dibayar → tidak bisa dibatalkan
    $this->post(route('pembelian.landed-costs.cancel', $cost), ['cancel_reason' => 'salah'])->assertSessionHas('error');
    expect($cost->fresh()->status)->toBe('posted');
    $this->get(route('pembelian.landed-costs.show', $cost))->assertOk()->assertSee('1.100,00')->assertSee('5.000,00');
});

it('batal sebelum dibayar: jurnal dibalik, HPP stok kembali, hutang ditutup', function () {
    $this->post(route('pembelian.landed-costs.store'), lcPayload(['action' => 'post']))->assertRedirect()->assertSessionMissing('error');
    $cost = LandedCost::sole();
    expect($cost->status)->toBe('posted');

    $this->post(route('pembelian.landed-costs.cancel', $cost), ['cancel_reason' => 'Tagihan dobel'])->assertRedirect()->assertSessionMissing('error');
    $cost->refresh();
    expect($cost->status)->toBe('cancelled')
        ->and((float) $this->a->fresh()->cost_price)->toBe(1000.0)
        ->and((float) $this->b->fresh()->cost_price)->toBe(4000.0)
        ->and(Invoice::find($cost->invoice_id)->status)->toBe(Invoice::STATUS_CANCELLED);

    $je = JournalEntry::where('source_type', LandedCost::class)->where('source_id', $cost->id)->get();
    foreach ($je->groupBy('coa_id') as $rows) {
        expect(round((float) $rows->sum('debit') - (float) $rows->sum('credit'), 2))->toBe(0.0);
    }
    $this->get(route('pembelian.payments.supplier-invoices', $this->trucking))->assertOk()->assertJsonCount(0, 'invoices');
});

it('validasi: non-HPP wajib akun beban, mata uang hanya IDR / mata uang PO dengan kurs PO', function () {
    $this->post(route('pembelian.landed-costs.store'), lcPayload(['lines' => [['description' => 'Asuransi', 'amount' => 50000, 'masuk_hpp' => 0]]]))
        ->assertSessionHasErrors('lines');
    $eur = Currency::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'to_rupiah' => 17000]);
    $this->post(route('pembelian.landed-costs.store'), lcPayload(['currency_id' => $eur->id]))->assertSessionHasErrors('currency_id');
    expect(LandedCost::count())->toBe(0);

    // Sea freight USD 50 × kurs PO 16.000 = 800.000 seluruhnya masuk HPP
    $this->post(route('pembelian.landed-costs.store'), lcPayload([
        'supplier_id' => $this->supplier->id, 'currency_id' => $this->usd->id,
        'lines' => [['description' => 'Sea freight', 'amount' => 50, 'ppn_amount' => 0, 'masuk_hpp' => 1]],
    ]))->assertSessionHasNoErrors();
    $cost = LandedCost::sole();
    expect($cost->exchange_rate)->toBe(16000.0)->and($cost->total_idr)->toBe(800000.0)->and($cost->hpp_total_idr)->toBe(800000.0);
});

it('averaging: stok produk sudah habis, biayanya langsung ke HPP penjualan (tidak ada stok yang menyerap)', function () {
    stkSetStock($this->b, $this->ctx['warehouse'], 0);
    $this->post(route('pembelian.landed-costs.store'), lcPayload(['action' => 'post']))->assertRedirect()->assertSessionMissing('error');
    $cost = LandedCost::sole();
    $alloc = $cost->allocations->keyBy('product_id');
    expect($alloc[$this->b->id]->stock_idr)->toBe(0.0)->and($alloc[$this->b->id]->sold_idr)->toBe(200000.0)
        ->and((float) $this->b->fresh()->cost_price)->toBe(4000.0)
        ->and((float) JournalEntry::where('source_type', LandedCost::class)->where('coa_id', $this->b->cogs_coa_id)->sum('debit'))->toBe(200000.0);
});

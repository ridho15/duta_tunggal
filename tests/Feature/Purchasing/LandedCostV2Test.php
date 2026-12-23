<?php

/**
 * Landed cost v2 (docs/sdlc/SPEC-landed-cost-v2.md; sketsa Ko Handy 30 Nov + jawaban 1 Des 2026):
 * Step 1 biaya supplier di invoice pembelian (masuk HPP), Step 2 biaya pihak ke-3 per REF, Step 3 tagihan vendor dari REF.
 * Serapan averaging: seluruh biaya ke HPP rata-rata stok tersisa; stok habis → HPP penjualan.
 */

use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseCost;
use App\Models\PurchaseCostBill;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use App\Models\VendorPayment;

beforeEach(function () {
    $this->ctx = purContext();
    $coa = fn (string $code, string $name, string $type) => ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_active' => true, 'opening_balance' => 0]);
    $this->pph23 = $coa('2120.02', 'Hutang PPh 23', 'Liability');
    $this->expense = $coa('6100', 'Beban Umum', 'Expense');
    $this->asuransi = $coa('6200.11', 'Biaya Asuransi Pengiriman', 'Expense');
    $this->unbilledCost = ChartOfAccount::where('code', '2100.20')->firstOrFail();   // dibuat migrasi
    $this->trucking = Supplier::factory()->create(['perusahaan' => 'CV Trucking Pihak Ketiga', 'cabang_id' => $this->ctx['cabang']->id]);

    // Sketsa: A 100 × 1.000, B 1.000 × 90, C 1 × 5.000
    $this->a = $this->ctx['product'];
    $this->a->forceFill(['name' => 'Barang A', 'cost_price' => 1000])->saveQuietly();
    $make = fn (string $name, float $cost) => Product::factory()->create([
        'sku' => 'LC2-' . strtoupper(substr(uniqid(), -6)), 'name' => $name, 'uom_id' => $this->ctx['uom']->id, 'cost_price' => $cost, 'sell_price' => $cost * 2,
        'inventory_coa_id' => $this->ctx['inventory']->id, 'unbilled_purchase_coa_id' => $this->ctx['unbilled']->id, 'cogs_coa_id' => $this->ctx['cogs']->id,
        'purchase_return_coa_id' => $this->ctx['purReturn']->id,
    ]);
    $this->b = $make('Barang B', 90);
    $this->c = $make('Barang C', 5000);

    [$this->po] = purOrder($this->ctx, 100, 1000);
    [$this->receipt] = purReceipt($this->ctx, $this->po, 100);
    foreach ([[$this->b, 1000, 90], [$this->c, 1, 5000]] as [$p, $qty, $price]) {
        $poi = PurchaseOrderItem::create(['purchase_order_id' => $this->po->id, 'product_id' => $p->id, 'quantity' => $qty, 'unit_price' => $price,
            'currency_id' => $this->ctx['idr']->id, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => 'Non Pajak']);
        PurchaseReceiptItem::create(['purchase_receipt_id' => $this->receipt->id, 'purchase_order_item_id' => $poi->id, 'product_id' => $p->id,
            'qty_received' => $qty, 'qty_accepted' => $qty, 'qty_rejected' => 0, 'warehouse_id' => $this->ctx['warehouse']->id, 'status' => 'completed']);
    }
    stkSetStock($this->a, $this->ctx['warehouse'], 100);
    stkSetStock($this->b, $this->ctx['warehouse'], 1000);
    stkSetStock($this->c, $this->ctx['warehouse'], 1);
    $this->actingAs($this->ctx['user']);
});

function lc2Invoice(array $fees = [], string $action = 'save_and_post', array $extra = []): Invoice
{
    $num = 'SUP-LC2-' . uniqid();
    test()->post(route('pembelian.invoices.store'), array_merge([
        'supplier_id' => test()->ctx['supplier']->id, 'purchase_receipts' => [test()->receipt->id], 'supplier_invoice_number' => $num,
        'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'action' => $action, 'fees' => $fees,
    ], $extra))->assertSessionHasNoErrors()->assertSessionMissing('error');

    return Invoice::where('supplier_invoice_number', $num)->firstOrFail();
}

function lc2Ref(Invoice $invoice, string $desc, float $amount, array $extra = [])
{
    return test()->post(route('pembelian.invoices.costs.store', $invoice), array_merge([
        'description' => $desc, 'amount' => $amount, 'currency_id' => test()->ctx['idr']->id, 'cost_date' => now()->toDateString(), 'masuk_hpp' => 1,
    ], $extra));
}

function lc2Gl(ChartOfAccount $coa, ?string $sourceType = null): float
{
    return round((float) JournalEntry::withoutGlobalScopes()->where('coa_id', $coa->id)->when($sourceType, fn ($q) => $q->where('source_type', $sourceType))
        ->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) n')->value('n'), 2);
}

it('angka sketsa: Step 1 handling + sea freight masuk HPP, Step 2 tiga REF; per pcs 11,2821 / 1,0154 / 56,41', function () {
    $invoice = lc2Invoice([
        ['name' => 'Handling', 'amount' => 500, 'masuk_hpp' => 1],
        ['name' => 'Sea freight', 'amount' => 800, 'masuk_hpp' => 1],
    ]);
    // Hutang supplier tetap termasuk biaya: 195.000 + 1.300
    expect((float) $invoice->total)->toBe(196300.0)
        ->and((float) AccountPayable::where('invoice_id', $invoice->id)->value('total'))->toBe(196300.0);
    $invJe = JournalEntry::withoutGlobalScopes()->where('source_type', Invoice::class)->where('source_id', $invoice->id)->get();
    expect((float) $invJe->where('coa_id', $this->unbilledCost->id)->sum('debit'))->toBe(1300.0)
        ->and((float) $invJe->where('coa_id', $this->expense->id)->sum('debit'))->toBe(0.0)
        ->and((float) $invJe->sum('debit'))->toBe((float) $invJe->sum('credit'));

    // Step 1 → 2 REF supplier, sudah diserap: 2100.20 bersih 0
    $supplierRefs = PurchaseCost::where('invoice_id', $invoice->id)->where('source', 'supplier')->orderBy('id')->get();
    $prefix = 'REF-' . now()->format('Ym') . '-';
    expect($supplierRefs->pluck('number')->all())->toBe([$prefix . '0001', $prefix . '0002'])
        ->and(lc2Gl($this->unbilledCost))->toBe(0.0);

    // Step 2: biaya pihak ke-3 F 500, G 300, H 100 (tanpa vendor), REF berurutan
    lc2Ref($invoice, 'Trucking Priok', 500)->assertSessionMissing('error');
    lc2Ref($invoice, 'EMKL', 300)->assertSessionMissing('error');
    lc2Ref($invoice, 'Biaya notul', 100)->assertSessionMissing('error');
    $refs = PurchaseCost::where('invoice_id', $invoice->id)->where('source', 'third_party')->orderBy('id')->get();
    expect($refs->pluck('number')->all())->toBe([$prefix . '0003', $prefix . '0004', $prefix . '0005'])
        ->and($refs->every(fn ($r) => $r->purchase_cost_bill_id === null))->toBeTrue()
        ->and(lc2Gl($this->unbilledCost))->toBe(-900.0);   // hutang biaya belum ditagih

    // Serapan total 2.200: A 51,28% = 1.128,21 → 11,2821/pcs; B 1.015,38 → 1,0154/pcs; C 56,41 → 56,41/pcs
    $items = $invoice->invoiceItem()->get()->keyBy('product_id');
    $absorbed = fn (Product $p) => round((float) \App\Models\PurchaseCostAllocation::where('invoice_item_id', $items[$p->id]->id)->sum('absorbed_idr'), 2);
    expect($absorbed($this->a))->toBe(1128.21)->and($absorbed($this->b))->toBe(1015.38)->and($absorbed($this->c))->toBe(56.41)
        ->and(round($absorbed($this->a) / 100, 4))->toBe(11.2821)
        ->and(round($absorbed($this->b) / 1000, 4))->toBe(1.0154)
        ->and(round($absorbed($this->c) / 1, 4))->toBe(56.41);
    // Seluruh stok masih ada → HPP rata-rata = unit price + per pcs
    expect((float) $this->a->fresh()->cost_price)->toEqualWithDelta(1011.2821, 0.0002)
        ->and((float) $this->b->fresh()->cost_price)->toEqualWithDelta(91.0154, 0.0002)
        ->and((float) $this->c->fresh()->cost_price)->toEqualWithDelta(5056.41, 0.0002)
        ->and(lc2Gl($this->ctx['inventory'], PurchaseCost::class))->toBe(2200.0);

    $this->get(route('pembelian.invoices.show', $invoice))->assertOk()
        ->assertSee('Biaya pembelian (landed cost)')->assertSee($prefix . '0005')->assertSee('Belum ditagih')
        ->assertSee('Ikut hutang supplier di invoice ini')->assertSee('51,28%')->assertSee('11,2821')->assertSee('1.011,28')
        ->assertSee('Handling (masuk HPP)');
});

it('Step 1: biaya tidak masuk HPP dan field lama other_fee tetap beban 6100 (perilaku lama), tanpa REF', function () {
    $invoice = lc2Invoice([['name' => 'Materai', 'amount' => 10000, 'masuk_hpp' => 0]], extra: ['other_fee' => 25000]);
    $je = JournalEntry::withoutGlobalScopes()->where('source_type', Invoice::class)->where('source_id', $invoice->id)->get();
    expect((float) $invoice->total)->toBe(230000.0)
        ->and((float) $je->where('coa_id', $this->expense->id)->sum('debit'))->toBe(35000.0)
        ->and((float) $je->where('coa_id', $this->unbilledCost->id)->sum('debit'))->toBe(0.0)
        ->and(PurchaseCost::count())->toBe(0)
        ->and((float) $this->a->fresh()->cost_price)->toBe(1000.0);
});

it('biaya tanpa Masuk HPP saat 6100 akun induk: wajib pilih akun beban, lalu jurnal ke akun itu (PINV-20261218-0001)', function () {
    $child = ChartOfAccount::firstOrCreate(['code' => '6100.09'], ['name' => 'Biaya Lain-lain', 'type' => 'Expense', 'is_active' => true, 'opening_balance' => 0]);
    $child->forceFill(['parent_id' => $this->expense->id])->saveQuietly();
    $num = 'SUP-LC2-' . uniqid();
    $payload = [
        'supplier_id' => $this->ctx['supplier']->id, 'purchase_receipts' => [$this->receipt->id], 'supplier_invoice_number' => $num,
        'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'action' => 'save_and_post',
        'fees' => [['name' => 'Materai', 'amount' => 10000, 'masuk_hpp' => 0]],
    ];

    $this->post(route('pembelian.invoices.store'), $payload)->assertSessionHasErrors('expense_coa_id');
    expect(Invoice::where('supplier_invoice_number', $num)->exists())->toBeFalse();

    $this->post(route('pembelian.invoices.store'), $payload + ['expense_coa_id' => $this->expense->id])->assertSessionHasErrors('expense_coa_id');

    $this->post(route('pembelian.invoices.store'), $payload + ['expense_coa_id' => $child->id])->assertSessionHasNoErrors()->assertSessionMissing('error');
    $invoice = Invoice::where('supplier_invoice_number', $num)->firstOrFail();
    $je = JournalEntry::withoutGlobalScopes()->where('source_type', Invoice::class)->where('source_id', $invoice->id)->get();
    expect($invoice->expense_coa_id)->toBe($child->id)
        ->and((float) $je->where('coa_id', $child->id)->sum('debit'))->toBe(10000.0)
        ->and((float) $je->where('coa_id', $this->expense->id)->sum('debit'))->toBe(0.0);
});

it('Step 1 di draf: ubah biaya supplier lalu posting → hutang termasuk biaya, REF terbentuk saat posting', function () {
    $invoice = lc2Invoice([['name' => 'Handling', 'amount' => 1000, 'masuk_hpp' => 1]], 'save_draft');
    expect(PurchaseCost::count())->toBe(0);
    $this->get(route('pembelian.invoices.edit', $invoice))->assertOk()->assertSee('Biaya dari supplier ini');
    $this->put(route('pembelian.invoices.update', $invoice), [
        'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'action' => 'update_and_post', 'other_fee' => 0,
        'fees' => [['name' => 'Handling', 'amount' => 1950, 'masuk_hpp' => 1], ['name' => 'Materai', 'amount' => 10000, 'masuk_hpp' => 0]],
    ])->assertSessionHasNoErrors()->assertSessionMissing('error');
    $invoice->refresh();
    expect((float) $invoice->total)->toBe(206950.0)
        ->and((float) AccountPayable::where('invoice_id', $invoice->id)->value('total'))->toBe(206950.0)
        ->and(PurchaseCost::sole()->amount_idr)->toBe(1950.0)
        ->and((float) $this->a->fresh()->cost_price)->toBe(1010.0)   // 1.000 × 1.950 / 195.000 / 100 pcs
        ->and(lc2Gl($this->expense))->toBe(10000.0)
        ->and(lc2Gl($this->unbilledCost))->toBe(0.0);
});

it('averaging: stok sebagian terjual → seluruh serapan ke stok tersisa; stok habis → HPP penjualan', function () {
    stkSetStock($this->b, $this->ctx['warehouse'], 200);   // 800 dari 1.000 sudah terjual
    stkSetStock($this->c, $this->ctx['warehouse'], 0);     // C habis
    $invoice = lc2Invoice();
    lc2Ref($invoice, 'Sea freight pihak ke-3', 195000)->assertSessionMissing('error');   // = total amount → serap 1:1 nilai

    $alloc = PurchaseCost::sole()->allocations->keyBy('product_id');
    // B: 90.000 diserap; seluruhnya ke 200 pcs tersisa: (90 × 200 + 90.000) / 200 = 540
    expect($alloc[$this->b->id]->absorbed_idr)->toBe(90000.0)->and($alloc[$this->b->id]->stock_idr)->toBe(90000.0)->and($alloc[$this->b->id]->sold_idr)->toBe(0.0)
        ->and((float) $this->b->fresh()->cost_price)->toBe(540.0)
        ->and($alloc[$this->b->id]->cost_before)->toBe(90.0)->and($alloc[$this->b->id]->cost_after)->toBe(540.0);
    // C: stok 0 → 5.000 langsung ke HPP penjualan, cost_price tetap
    expect($alloc[$this->c->id]->sold_idr)->toBe(5000.0)->and((float) $this->c->fresh()->cost_price)->toBe(5000.0)
        ->and(lc2Gl($this->ctx['cogs'], PurchaseCost::class))->toBe(5000.0)
        ->and(lc2Gl($this->ctx['inventory'], PurchaseCost::class))->toBe(190000.0);
});

it('Step 2 ditolak saat invoice draf dan setelah LUNAS, dengan pesan sebab + solusi', function () {
    $invoice = lc2Invoice(action: 'save_draft');
    lc2Ref($invoice, 'Trucking', 1000)->assertSessionHas('error', fn ($m) => str_contains($m, 'draf') && str_contains($m, 'Solusi'));

    $this->post(route('pembelian.invoices.post', $invoice))->assertSessionMissing('error');
    AccountPayable::where('invoice_id', $invoice->id)->update(['paid' => 195000, 'remaining' => 0, 'paid_original' => 195000, 'remaining_original' => 0, 'status' => 'Lunas']);
    Invoice::whereKey($invoice->id)->update(['status' => Invoice::STATUS_PAID]);
    lc2Ref($invoice, 'Biaya notul', 1000)->assertSessionHas('error', fn ($m) => str_contains($m, 'LUNAS'));
    expect(PurchaseCost::count())->toBe(0);
    $this->get(route('pembelian.invoices.show', $invoice))->assertOk()->assertSee('Tambah biaya tidak tersedia')->assertDontSee('Simpan &amp; posting REF', false);
});

it('Step 3: tagihan vendor multi-REF + PPN; 2100.20 nol; REF tidak bisa ditagih dua kali; bayar dengan PPh 23', function () {
    $invoice = lc2Invoice();
    lc2Ref($invoice, 'Trucking Priok', 300000);
    lc2Ref($invoice, 'Trucking gudang', 200000);
    lc2Ref($invoice, 'Asuransi', 50000, ['masuk_hpp' => 0, 'expense_coa_id' => $this->asuransi->id]);
    [$r1, $r2, $r3] = PurchaseCost::orderBy('id')->get()->all();
    expect(lc2Gl($this->unbilledCost))->toBe(-550000.0)->and(lc2Gl($this->asuransi))->toBe(50000.0);

    $this->get(route('pembelian.cost-bills.ref-search', ['q' => 'REF']))->assertOk()->assertJsonCount(3, 'results');
    $this->get(route('pembelian.cost-bills.create', ['ref_ids' => [$r1->id]]))->assertOk()->assertSee($r1->number);

    $payload = fn (array $ids) => [
        'supplier_id' => $this->trucking->id, 'ref_ids' => $ids, 'ppn_amount' => 55000, 'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(14)->toDateString(), 'supplier_ref' => 'TRK-778', 'tax_invoice_number' => '010.000-26.00000001',
    ];
    $this->post(route('pembelian.cost-bills.store'), $payload([$r1->id, $r2->id, $r3->id]))->assertRedirect()->assertSessionMissing('error');
    $bill = PurchaseCostBill::sole();
    expect($bill->number)->toBe('TBV-' . now()->format('Ym') . '-0001')->and($bill->subtotal)->toBe(550000.0)->and($bill->total)->toBe(605000.0);
    $ap = AccountPayable::where('invoice_id', $bill->invoice_id)->sole();
    expect((float) $ap->remaining)->toBe(605000.0)->and($ap->supplier_id)->toBe($this->trucking->id);
    $je = $bill->journalEntries()->withoutGlobalScopes()->get();
    expect((float) $je->sum('debit'))->toBe(605000.0)->and((float) $je->sum('credit'))->toBe(605000.0)
        ->and((float) $je->where('coa_id', $this->ctx['vatIn']->id)->sum('debit'))->toBe(55000.0)
        ->and((float) $je->where('coa_id', $this->ctx['ap']->id)->sum('credit'))->toBe(605000.0)
        ->and(lc2Gl($this->unbilledCost))->toBe(0.0)
        ->and(PurchaseCost::whereNull('purchase_cost_bill_id')->count())->toBe(0);

    // REF hanya bisa ditagih sekali
    $this->post(route('pembelian.cost-bills.store'), $payload([$r1->id]))->assertSessionHasErrors('ref_ids');
    expect(PurchaseCostBill::count())->toBe(1);
    $this->get(route('pembelian.cost-bills.ref-search'))->assertOk()->assertJsonCount(0, 'results');

    // Tagihan bukan faktur penjualan; muncul di halaman invoice pembelian sebagai "ditagih ke"
    expect(Invoice::sales()->whereKey($bill->invoice_id)->exists())->toBeFalse();
    $this->get(route('pembelian.invoices.show', $invoice))->assertOk()->assertSee('Ditagih ke CV Trucking Pihak Ketiga')->assertSee($bill->number);
    $this->get(route('pembelian.cost-bills.index'))->assertOk()->assertSee($bill->number)->assertSee('Belum dibayar');
    $this->get(route('pembelian.cost-bills.show', $bill))->assertOk()->assertSee('TRK-778')->assertSee('605.000');

    // Pembayaran Hutang: tagihan tampil dan bisa dibayar dengan potong PPh 23 (2% × 550.000)
    $this->get(route('pembelian.payments.supplier-invoices', $this->trucking))->assertOk()->assertJsonPath('invoices.0.id', $bill->invoice_id);
    $this->post(route('pembelian.payments.store'), [
        'action' => 'save_and_post', 'supplier_id' => $this->trucking->id, 'cabang_id' => $this->ctx['cabang']->id, 'payment_date' => now()->toDateString(),
        'payment_method' => 'Cash', 'coa_id' => $this->ctx['bank']->id, 'selected_invoices' => [$bill->invoice_id],
        'allocations' => [$bill->invoice_id => 605000], 'pph23' => [$bill->invoice_id => 11000],
    ])->assertRedirect()->assertSessionMissing('error');
    $pay = VendorPayment::sole();
    expect((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(0.0)
        ->and((float) $pay->journalEntries()->withoutGlobalScopes()->where('coa_id', $this->ctx['bank']->id)->sum('credit'))->toBe(594000.0)
        ->and((float) $pay->journalEntries()->withoutGlobalScopes()->where('coa_id', $this->pph23->id)->sum('credit'))->toBe(11000.0);

    // Sudah dibayar → tagihan tidak bisa dibatalkan
    $this->post(route('pembelian.cost-bills.cancel', $bill), ['cancel_reason' => 'salah'])->assertSessionHas('error', fn ($m) => str_contains($m, 'Pembayaran Hutang'));
    expect($bill->fresh()->status)->toBe('posted');
});

it('batal tagihan (belum dibayar) → REF kembali belum ditagih; batal REF → jurnal dibalik, HPP stok kembali', function () {
    $invoice = lc2Invoice();
    lc2Ref($invoice, 'Trucking', 195000);
    $ref = PurchaseCost::sole();
    expect((float) $this->a->fresh()->cost_price)->toBe(2000.0);   // (1000 × 100 + 100.000) / 100

    $this->post(route('pembelian.cost-bills.store'), [
        'supplier_id' => $this->trucking->id, 'ref_ids' => [$ref->id], 'ppn_amount' => 0, 'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(14)->toDateString(), 'supplier_ref' => 'TRK-1',
    ])->assertSessionMissing('error');
    $bill = PurchaseCostBill::sole();

    // REF sudah ditagih → tidak bisa dibatalkan sebelum tagihannya dibatalkan
    $this->post(route('pembelian.invoices.costs.cancel', [$invoice, $ref]), ['cancel_reason' => 'dobel'])->assertSessionHas('error', fn ($m) => str_contains($m, $bill->number));

    $this->post(route('pembelian.cost-bills.cancel', $bill), ['cancel_reason' => 'Vendor salah tagih'])->assertSessionMissing('error');
    expect($bill->fresh()->status)->toBe('cancelled')->and($ref->fresh()->purchase_cost_bill_id)->toBeNull()
        ->and(Invoice::withoutGlobalScopes()->find($bill->invoice_id)->status)->toBe(Invoice::STATUS_CANCELLED)
        ->and(lc2Gl($this->unbilledCost))->toBe(-195000.0);
    $this->get(route('pembelian.payments.supplier-invoices', $this->trucking))->assertOk()->assertJsonCount(0, 'invoices');

    // 40 pcs A terjual setelah REF: batal REF → HPP stok tersisa turun kembali, porsi stok yang sudah keluar ke HPP
    stkSetStock($this->a, $this->ctx['warehouse'], 60);
    $this->post(route('pembelian.invoices.costs.cancel', [$invoice, $ref]), ['cancel_reason' => 'Biaya dobel'])->assertSessionMissing('error');
    expect($ref->fresh()->status)->toBe('cancelled')
        ->and((float) $this->a->fresh()->cost_price)->toBe(1000.0)       // (2000 × 60 − 60.000) / 60
        ->and((float) $this->b->fresh()->cost_price)->toBe(90.0)
        ->and(lc2Gl($this->unbilledCost))->toBe(0.0)
        ->and(lc2Gl($this->ctx['cogs'], PurchaseCost::class))->toBe(-40000.0);   // 40% porsi A yang sudah keluar
    $je = $ref->journalEntries()->withoutGlobalScopes()->get();
    expect(round((float) $je->sum('debit'), 2))->toBe(round((float) $je->sum('credit'), 2));
});

it('batal invoice pembelian: ditolak bila ada REF pihak ke-3 aktif; biaya supplier masuk HPP ikut dibalik', function () {
    $invoice = lc2Invoice([['name' => 'Handling', 'amount' => 19500, 'masuk_hpp' => 1]]);
    expect((float) $this->a->fresh()->cost_price)->toBe(1100.0);   // 10% serap → 10.000 / 100 pcs
    lc2Ref($invoice, 'Trucking', 1000);
    $ref = PurchaseCost::where('source', 'third_party')->sole();

    $this->post(route('pembelian.invoices.cancel', $invoice), ['cancel_reason' => 'Salah input'])->assertSessionHas('error', fn ($m) => str_contains($m, $ref->number));
    $this->post(route('pembelian.invoices.costs.cancel', [$invoice, $ref]), ['cancel_reason' => 'salah'])->assertSessionMissing('error');
    $this->post(route('pembelian.invoices.cancel', $invoice), ['cancel_reason' => 'Salah input'])->assertSessionMissing('error');

    expect($invoice->fresh()->status)->toBe(Invoice::STATUS_CANCELLED)
        ->and(PurchaseCost::where('source', 'supplier')->sole()->status)->toBe('cancelled')
        ->and((float) $this->a->fresh()->cost_price)->toBe(1000.0)
        ->and(lc2Gl($this->unbilledCost))->toBe(0.0);
});

it('akses: aksi biaya dan halaman Tagihan Biaya Vendor terdaftar di katalog; menu lama Biaya Landed Cost hilang', function () {
    expect(\App\Support\Access::keyForRoute('pembelian.invoices.costs.store'))->toBe('pembelian.invoices.costs')
        ->and(\App\Support\Access::keyForRoute('pembelian.cost-bills.store'))->toBe('pembelian.cost-bills.create')
        ->and(\App\Support\Access::keyForRoute('pembelian.cost-bills.cancel'))->toBe('pembelian.cost-bills.cancel')
        ->and(\Illuminate\Support\Facades\Route::has('pembelian.landed-costs.index'))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Schema::hasTable('landed_costs'))->toBeFalse();
    $this->get(route('pembelian.cost-bills.index'))->assertOk()->assertSee('Belum ada tagihan biaya vendor');
    $this->get(route('pembelian.cost-bills.create'))->assertOk()->assertSee('Belum ada REF yang bisa ditagih');
});

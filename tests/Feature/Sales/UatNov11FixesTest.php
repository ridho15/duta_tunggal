<?php

/**
 * Temuan UAT 11 Nov 2026:
 *  B1 SO yang ditolak kasir/dibatalkan melepaskan Penawaran agar bisa dipakai lagi; SO tolak bisa disalin ke SO baru.
 *  B2 Referensi penawaran terbawa ke form SO.
 *  B3 Tipe pajak SO tersimpan beserta tarifnya.
 *  B4 Titip dana (deposit) customer COD tanpa invoice; verifikasi kasir memakai semua baris deposit aktif.
 *  A2 Form penawaran tidak lagi memuat seluruh master customer/produk.
 */

use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Services\SaleOrderCashierVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function uatSoPayload(array $ctx, array $extra = [], array $item = []): array
{
    return array_merge([
        'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'order_date' => now()->toDateString(),
        'tipe_pengiriman' => 'Kirim Langsung', 'currency_id' => $ctx['idr']->id, 'action' => 'draft',
        'items' => [array_merge(['product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0], $item)],
    ], $extra);
}

function uatApprovedQuotation(array $ctx): Quotation
{
    $q = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
        'status' => Quotation::STATUS_APPROVE, 'valid_until' => now()->addDays(10)]);
    QuotationItem::factory()->create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 10000, 'discount' => 0]);

    return $q;
}

it('B1: penawaran bisa dipakai lagi setelah SO-nya ditolak atau dibatalkan', function (string $status) {
    $ctx = stkContext();
    $quotation = uatApprovedQuotation($ctx);
    $so = SaleOrder::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'quotation_id' => $quotation->id, 'status' => 'approved']);

    expect($quotation->fresh()->unusableReasonForSaleOrder())->not->toBeNull()
        ->and(Quotation::usable()->whereKey($quotation->id)->exists())->toBeFalse();

    $so->forceFill(['status' => $status])->save();

    expect($quotation->fresh()->unusableReasonForSaleOrder())->toBeNull()
        ->and(Quotation::usable()->whereKey($quotation->id)->exists())->toBeTrue();
})->with(['reject', 'canceled']);

it('B1/B2: form SO dapat menyalin SO yang ditolak dan membawa item penawaran', function () {
    $ctx = stkContext();
    $quotation = uatApprovedQuotation($ctx);
    $rejected = SaleOrder::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'reject', 'tipe_pengiriman' => 'Ambil Sendiri']);
    SaleOrderItem::factory()->create(['sale_order_id' => $rejected->id, 'product_id' => $ctx['product']->id, 'quantity' => 7, 'unit_price' => 12000, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => null]);

    $this->actingAs($ctx['user'])->get(route('penjualan.so.create', ['copy_from' => $rejected->id]))
        ->assertOk()
        ->assertViewHas('copyFrom', fn ($c) => $c?->id === $rejected->id)
        ->assertViewHas('prefillItems', fn ($items) => count($items) === 1 && (float) $items[0]['quantity'] === 7.0);

    // SO baru: default PPN Inklusif (Ko Handy 9 Des 2026)
    $this->get(route('penjualan.so.create'))->assertOk()->assertViewHas('prefillTaxType', 'Inklusif')
        ->assertSee('<option value="Inklusif" selected>', false);

    $this->get(route('penjualan.so.create', ['quotation_id' => $quotation->id]))
        ->assertOk()
        ->assertSee($quotation->quotation_number)
        ->assertViewHas('prefillItems', fn ($items) => count($items) === 1 && (float) $items[0]['unit_price'] === 10000.0);
});

it('B3: tipe pajak SO tersimpan beserta tarifnya dan masuk ke total', function () {
    $ctx = stkContext();

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), uatSoPayload($ctx, ['tax_type' => 'Eksklusif']))->assertSessionHasNoErrors();
    $item = SaleOrder::latest('id')->first()->saleOrderItem()->first();
    expect($item->tipe_pajak)->toBe(\App\Support\TaxTypeHelper::EKLUSIF)->and((float) $item->tax)->toBeGreaterThan(0.0);

    $this->post(route('penjualan.so.store'), uatSoPayload($ctx, ['tax_type' => 'None']))->assertSessionHasNoErrors();
    $item = SaleOrder::latest('id')->first()->saleOrderItem()->first();
    expect($item->tipe_pajak)->toBe('none')->and((float) $item->tax)->toBe(0.0);

    $this->post(route('penjualan.so.store'), uatSoPayload($ctx, ['tax_type' => 'Ngawur']))->assertSessionHasErrors('tax_type');
});

it('B4: titip dana tanpa invoice tercatat sebagai deposit aktif dan jurnalnya seimbang', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $kas = ChartOfAccount::firstOrCreate(['code' => '1110.01'], ['name' => 'Kas Operasional', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);

    $this->actingAs($ctx['user'])->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $kas->id, 'deposit_amount' => 750000, 'notes' => 'COD bayar di muka',
    ])->assertSessionHasNoErrors()->assertRedirect(route('penjualan.receipts.index', ['tab' => 'titip']));   // langsung ke tab Titip Dana untuk cetak voucher

    $deposit = Deposit::where('from_model_type', Customer::class)->where('from_model_id', $ctx['customer']->id)->sole();
    expect((float) $deposit->remaining_amount)->toBe(750000.0)->and($deposit->status)->toBe('active')
        ->and($ctx['customer']->fresh()->depositBalance())->toBe(750000.0);

    $entries = \App\Models\JournalEntry::where('source_type', Deposit::class)->where('source_id', $deposit->id)->get();
    expect($entries)->not->toBeEmpty()
        ->and(round((float) $entries->sum('debit'), 2))->toBe(round((float) $entries->sum('credit'), 2));

    // Tanpa invoice dan tanpa nominal titip → ditolak
    $this->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash', 'coa_id' => $kas->id,
    ])->assertSessionHasErrors('selected_invoices');
});

it('titip dana lewat Transfer untuk customer yang masih punya invoice terbuka: form punya pilihan Titip dana, tersimpan sebagai deposit, invoice tidak tersentuh', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $bank = ChartOfAccount::firstOrCreate(['code' => '1112.01'], ['name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 2000000]);
    $invoice = ctlInvoiceWithAr($ctx, $so, 2000000);

    $this->actingAs($ctx['user'])->get(route('penjualan.receipts.create'))->assertOk()->assertSee('Titip dana (tanpa invoice)');

    $this->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Transfer',
        'coa_id' => $bank->id, 'payment_reference' => 'TRF-0812', 'deposit_amount' => 1500000, 'notes' => 'Titipan transfer',
    ])->assertSessionHasNoErrors()->assertRedirect(route('penjualan.receipts.index', ['tab' => 'titip']));

    // Giro / cek belum cair tidak boleh jadi saldo titip (Ko Handy 14 Des 2026).
    $before = Deposit::count();
    $this->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Giro',
        'coa_id' => $bank->id, 'payment_reference' => 'GR-001', 'deposit_amount' => 500000, 'giro_due_date' => now()->addDays(30)->toDateString(),
    ])->assertSessionHasErrors('payment_method');
    expect(Deposit::count())->toBe($before);

    expect($ctx['customer']->fresh()->depositBalance())->toBe(1500000.0)
        ->and((float) \App\Models\AccountReceivable::where('invoice_id', $invoice->id)->value('remaining'))->toBe(2000000.0);
});

// Audit penjualan #3: verifikasi kasir kini MENCADANGKAN saldo (tanpa memotong remaining_amount / tanpa jurnal); saldo bebas
// (availableForCustomer) turun, liabilitas deposit tetap sampai invoice SO terbit dan melunasi piutang.
it('B4: verifikasi kasir mencadangkan saldo dari beberapa baris deposit aktif dan refund melepasnya', function () {
    config(['sales.controls.cod_deposit_lock' => true]); // mode lama: titipan dikunci + lunas otomatis
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    $coa = ChartOfAccount::factory()->create();
    $mk = fn ($amt) => Deposit::create(['deposit_number' => 'DEP-'.uniqid(), 'from_model_type' => Customer::class, 'from_model_id' => $ctx['customer']->id,
        'amount' => $amt, 'used_amount' => 0, 'remaining_amount' => $amt, 'coa_id' => $coa->id, 'payment_coa_id' => $coa->id, 'status' => 'active', 'created_by' => $ctx['user']->id]);
    $d1 = $mk(150000);
    $d2 = $mk(100000);

    $so = SaleOrder::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'request_approve', 'tipe_pengiriman' => 'Ambil Sendiri', 'shipping_cost' => 0, 'total_amount' => 200000]);
    SaleOrderItem::factory()->create(['sale_order_id' => $so->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 100000, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => null]);

    $service = app(SaleOrderCashierVerification::class);
    $service->verify($so->fresh(), null, null, $ctx['user']);

    expect((float) $d1->fresh()->remaining_amount)->toBe(150000.0)
        ->and((float) $d2->fresh()->remaining_amount)->toBe(100000.0)
        ->and(Deposit::reservedForCustomer($ctx['customer']->id, $so->id))->toBe(200000.0)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(50000.0);

    expect($service->refund($so->fresh(), $ctx['user']))->toBe(200000.0);
    expect(Deposit::availableForCustomer($ctx['customer']->id))->toBe(250000.0)
        ->and((float) $d1->fresh()->remaining_amount)->toBe(150000.0)
        ->and((float) $d2->fresh()->remaining_amount)->toBe(100000.0);
});

it('Titipan COD tidak dikunci (default 14 Des): verifikasi kasir hanya cek saldo, saldo yang sama bisa dipakai SO lain', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    $coa = ChartOfAccount::factory()->create();
    Deposit::create(['deposit_number' => 'DEP-'.uniqid(), 'from_model_type' => Customer::class, 'from_model_id' => $ctx['customer']->id,
        'amount' => 250000, 'used_amount' => 0, 'remaining_amount' => 250000, 'coa_id' => $coa->id, 'payment_coa_id' => $coa->id, 'status' => 'active', 'created_by' => $ctx['user']->id]);
    $mkSo = function ($total) use ($ctx) {
        $so = SaleOrder::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => 'request_approve', 'tipe_pengiriman' => 'Ambil Sendiri', 'shipping_cost' => 0, 'total_amount' => $total]);
        SaleOrderItem::factory()->create(['sale_order_id' => $so->id, 'product_id' => $ctx['product']->id, 'quantity' => 1, 'unit_price' => $total, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => null]);

        return $so;
    };
    $service = app(SaleOrderCashierVerification::class);

    $so1 = $mkSo(200000);
    $service->verify($so1->fresh(), null, null, $ctx['user']);
    expect(Deposit::reservedForCustomer($ctx['customer']->id, $so1->id))->toBe(0.0)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(250000.0);

    // SO kedua tetap bisa diverifikasi dari saldo yang sama (tidak dikunci SO pertama).
    $so2 = $mkSo(200000);
    $service->verify($so2->fresh(), null, null, $ctx['user']);
    expect($so2->fresh()->isCashierApproved())->toBeTrue();

    // Saldo kurang tetap ditolak.
    $so3 = $mkSo(300000);
    expect(fn () => $service->verify($so3->fresh(), null, null, $ctx['user']))->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('A2: form penawaran tidak memuat seluruh master customer/produk', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    Customer::factory()->count(3)->create(['cabang_id' => $ctx['cabang']->id]);

    $this->actingAs($ctx['user'])->get(route('penjualan.quotations.create'))
        ->assertOk()
        ->assertViewHas('customers', fn ($c) => count($c) === 0)
        ->assertViewHas('products', fn ($p) => count($p) === 0)
        ->assertSee('so\\/products\\/search', false);
});

it('UAT 12 Nov: tombol Setujui penawaran berada dalam scope Alpine (layout <main x-data>) dan modal punya kolom alasan untuk pembuat', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id,
        'status' => Quotation::STATUS_REQUEST_APPROVE, 'created_by' => $ctx['user']->id, 'valid_until' => now()->addDays(10)]);

    $this->actingAs($ctx['user'])->get(route('penjualan.quotations.show', $quotation))
        ->assertOk()
        ->assertSee('<main x-data', false)
        ->assertSee("open-modal-approve-quotation", false)
        ->assertSee('name="override_reason"', false);
});

it('Kasus Dwi Sukses: SO partial selesai tidak tampil Buat DO dan sisa titipan terbuka untuk SO lain', function () {
    config(['sales.controls.cod_deposit_lock' => true]); // pastikan mode lock maupun cadangan historis tetap melepas sisa
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    $coa = ChartOfAccount::factory()->create();
    Deposit::create([
        'deposit_number' => 'DEP-'.uniqid(),
        'from_model_type' => Customer::class,
        'from_model_id' => $ctx['customer']->id,
        'amount' => 250000,
        'used_amount' => 0,
        'remaining_amount' => 250000,
        'coa_id' => $coa->id,
        'payment_coa_id' => $coa->id,
        'status' => 'active',
        'created_by' => $ctx['user']->id,
    ]);

    // SO-1 COD Rp 250.000 (91 pcs -> baru 84 terkirim, sisa 7 pcs stok kosong)
    $so1 = SaleOrder::factory()->create([
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'status' => 'request_approve',
        'tipe_pengiriman' => 'Kirim Langsung',
        'shipping_cost' => 0,
        'total_amount' => 250000,
        'created_by' => $ctx['user']->id,
    ]);
    SaleOrderItem::factory()->create([
        'sale_order_id' => $so1->id,
        'product_id' => $ctx['product']->id,
        'quantity' => 91,
        'delivered_quantity' => 84,
        'unit_price' => 250000 / 91,
        'discount' => 0,
        'tax' => 0,
        'tipe_pajak' => null,
    ]);

    $verifier = app(SaleOrderCashierVerification::class);
    $verifier->verify($so1->fresh(), null, null, $ctx['user']);
    $so1->forceFill(['status' => 'partially_delivered'])->save();

    expect(Deposit::reservedForCustomer($ctx['customer']->id, $so1->id))->toBe(250000.0)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(0.0);

    // SO-1 ditandai Selesai karena sisa 7 pcs stok kosong -> sisa cadangan dilepas otomatis
    app(\App\Services\SalesOrderService::class)->completed($so1->fresh());

    expect($so1->fresh()->status)->toBe('completed')
        ->and(Deposit::reservedForCustomer($ctx['customer']->id, $so1->id))->toBe(0.0)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(250000.0);

    // Detail SO-1 yang sudah Selesai tidak boleh menampilkan tombol Buat DO untuk sisa 7 pcs
    $this->actingAs($ctx['user'])->get(route('penjualan.so.show', $so1))
        ->assertOk()
        ->assertSee('84 dari 91 pcs (selesai)')
        ->assertDontSee('+ Buat DO dari SO ini')
        ->assertDontSee('Buat DO untuk sisa');

    // Akses langsung URL Buat DO untuk SO yang sudah Selesai tetap ditolak guard
    $this->actingAs($ctx['user'])->get(route('penjualan.do.create', ['so_id' => $so1->id]))
        ->assertRedirect(route('penjualan.so.show', $so1->id))
        ->assertSessionHas('error');

    // Sisa titipan tetap OPEN untuk SO baru selama amount cukup (baik mode lock aktif maupun nonaktif)
    $so2 = SaleOrder::factory()->create([
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'status' => 'request_approve',
        'tipe_pengiriman' => 'Kirim Langsung',
        'shipping_cost' => 0,
        'total_amount' => 200000,
        'created_by' => $ctx['user']->id,
    ]);
    SaleOrderItem::factory()->create([
        'sale_order_id' => $so2->id,
        'product_id' => $ctx['product']->id,
        'quantity' => 2,
        'unit_price' => 100000,
        'discount' => 0,
        'tax' => 0,
        'tipe_pajak' => null,
    ]);

    $verifier->verify($so2->fresh(), null, null, $ctx['user']);
    expect($so2->fresh()->isCashierApproved())->toBeTrue();
});

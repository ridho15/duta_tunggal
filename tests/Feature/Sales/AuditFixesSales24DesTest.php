<?php

/**
 * Regresi temuan audit 24 Des 2026 (penjualan & akuntansi): Nota Kredit ongkir baru, anti klik ganda penerimaan & titip
 * dana, halaman Buat Faktur tanpa N+1, umur piutang/hutang per tanggal, akun nonaktif di Neraca Saldo / Neraca, saldo awal
 * per cabang, Arus Kas gagal, otorisasi Batalkan Faktur, dan pencairan giro dengan selisih Pembulatan.
 */

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SuratJalan;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\Reports\AgeingReportService;
use App\Services\Reports\CashFlowReportService;
use App\Services\TrialBalanceService;
use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function asd24Ctx(): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['bank'] = ChartOfAccount::query()->where('code', '1112.01')->firstOrFail();
    $ctx['bank']->forceFill(['is_cash_bank' => true])->save();
    ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);

    return $ctx;
}

/** SJ terbit (10 pcs @ 10.000, PPN 11% eksklusif) untuk $ctx, dibuat lewat route. */
function asd24Sj($test, array $ctx): SuratJalan
{
    stkSetStock($ctx['product'], $ctx['warehouse'], 50);
    [$so, $soItem] = stkSaleOrder($ctx, 10, [], ['tax' => 11, 'tipe_pajak' => 'Eksklusif']);
    $do = stkDeliveryOrder($ctx, $so, $soItem, 10, 'approved');
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();

    return SuratJalan::latest('id')->firstOrFail();
}

function asd24Invoice($test, array $ctx, SuratJalan $sj, float $ongkir = 0): Invoice
{
    $test->actingAs($ctx['user'])->post(route('penjualan.invoices.store'), [
        'surat_jalan_ids' => [$sj->id], 'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(), 'cabang_id' => $ctx['cabang']->id, 'other_fee' => $ongkir,
    ])->assertSessionHasNoErrors();

    return Invoice::latest('id')->firstOrFail();
}

/** Saldo debit - kredit per akun untuk satu sumber jurnal. */
function asd24Net(string $sourceType, int $sourceId): array
{
    return JournalEntry::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', $sourceId)
        ->groupBy('coa_id')->select('coa_id', DB::raw('SUM(debit) - SUM(credit) AS net'))
        ->pluck('net', 'coa_id')->map(fn ($v) => round((float) $v, 2))->all();
}

it('nota kredit pembatalan mengkredit penuh faktur berongkir baru dan membalik pendapatan ongkir + PPN-nya', function () {
    config(['sales.controls.credit_notes' => true]);
    $ctx = asd24Ctx();
    Permission::firstOrCreate(['name' => 'approve credit note', 'guard_name' => 'web']);
    $ctx['user']->givePermissionTo('approve credit note');
    $inv = asd24Invoice($this, $ctx, asd24Sj($this, $ctx), 50000);

    $shipDpp = (float) $inv->shipping_dpp;
    $shipTax = (float) $inv->shipping_tax;
    expect($shipDpp)->toBe(50000.0)->and($shipTax)->toBeGreaterThan(0.0);

    $svc = app(CreditNoteService::class);
    expect($svc->creditableShipping($inv))->toBe(round($shipDpp + $shipTax, 2));

    $note = $svc->draft($inv, CreditNote::TYPE_CANCELLATION, [], 'Faktur salah tanggal, dibatalkan penuh', [], $ctx['user']);
    expect(round((float) $note->total, 2))->toBe(round((float) $inv->total, 2));

    $svc->issue($note, $ctx['user']);
    expect($svc->creditableShipping($inv->fresh()))->toBe(0.0);

    $noteNet = asd24Net(CreditNote::class, $note->id);
    $vat = ChartOfAccount::where('code', '2120.06')->value('id');
    $sales = ChartOfAccount::where('code', '4000')->value('id');
    $itemTax = round((float) $inv->invoiceItem()->sum('tax_amount'), 2);

    // Pendapatan ongkir dibalik ke akun penjualan yang dikredit invoice; PPN ongkir ikut pembalikan PPN Keluaran
    expect($noteNet[$sales] ?? 0)->toBe($shipDpp)
        ->and($noteNet[$vat] ?? 0)->toBe(round($itemTax + $shipTax, 2))
        ->and(round(array_sum($noteNet), 2))->toBe(0.0);

    // Invoice + Nota Kredit: PPN Keluaran netral
    $invNet = asd24Net(Invoice::class, $inv->id);
    expect(round(($invNet[$vat] ?? 0) + ($noteNet[$vat] ?? 0), 2))->toBe(0.0);
});

it('klik ganda simpan penerimaan atau titip dana dengan token yang sama hanya membuat satu dokumen', function () {
    $ctx = asd24Ctx();
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 1000000]);
    $inv = ctlInvoiceWithAr($ctx, $so, 1000000);
    $payload = [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $ctx['bank']->id, 'selected_invoices' => [$inv->id], 'invoice_receipts' => [$inv->id => 400000],
        'submit_token' => 'tok-receipt-1',
    ];

    $this->actingAs($ctx['user'])->post(route('penjualan.receipts.store'), $payload)->assertSessionHasNoErrors();
    $receipt = CustomerReceipt::latest('id')->firstOrFail();
    $this->post(route('penjualan.receipts.store'), $payload)
        ->assertRedirect(route('penjualan.receipts.show', $receipt->id))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'data kedua tidak dibuat'));

    expect(CustomerReceipt::count())->toBe(1)
        ->and((float) AccountReceivable::where('invoice_id', $inv->id)->value('remaining'))->toBe(600000.0);

    $deposit = [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $ctx['bank']->id, 'deposit_amount' => 250000, 'submit_token' => 'tok-deposit-1',
    ];
    $this->post(route('penjualan.receipts.store'), $deposit)->assertSessionHasNoErrors();
    $this->post(route('penjualan.receipts.store'), $deposit)->assertSessionHas('success', fn ($m) => str_contains($m, 'data kedua tidak dibuat'));
    expect(Deposit::count())->toBe(1);

    // Token baru = penerimaan baru (bukan diblokir)
    $this->post(route('penjualan.receipts.store'), ['submit_token' => 'tok-receipt-2'] + $payload)->assertSessionHasNoErrors();
    expect(CustomerReceipt::count())->toBe(2);

    $this->get(route('penjualan.receipts.create'))->assertOk()->assertSee('name="submit_token"', false);
});

it('halaman buat faktur hanya memuat SJ yang belum difakturkan tanpa query per SJ', function () {
    $ctx = asd24Ctx();
    $invoiced = asd24Sj($this, $ctx);
    $open = asd24Sj($this, $ctx);
    asd24Invoice($this, $ctx, $invoiced);

    $jsonQueries = 0;
    DB::listen(function ($q) use (&$jsonQueries) {
        if (str_contains($q->sql, 'surat_jalan_ids')) {
            $jsonQueries++;
        }
    });

    $this->get(route('penjualan.invoices.create'))->assertOk()
        ->assertViewHas('availableSJs', fn ($sjs) => $sjs->pluck('id')->all() === [$open->id]);
    expect($jsonQueries)->toBeLessThanOrEqual(1);
});

it('umur piutang & hutang per tanggal: dokumen sesudah tanggal tidak ikut, pelunasan sesudah tanggal dihitung belum lunas', function () {
    $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));
    $ctx = asd24Ctx();
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 1000000]);
    $paidLater = ctlInvoiceWithAr($ctx, $so, 1000000);
    $paidLater->forceFill(['invoice_date' => now()->subDays(10)->toDateString(), 'due_date' => now()->subDays(5)->toDateString()])->saveQuietly();
    ctlPaidReceipt($ctx, $paidLater, 1000000);   // dibayar hari ini

    $newer = ctlInvoiceWithAr($ctx, $so, 500000);
    $newer->forceFill(['invoice_date' => now()->toDateString()])->saveQuietly();

    $svc = app(AgeingReportService::class);
    $yesterday = now()->subDay()->toDateString();

    $asOfYesterday = $svc->getReceivableRecords(['as_of_date' => $yesterday]);
    expect($asOfYesterday->pluck('invoice_id')->all())->toBe([$paidLater->id])
        ->and((float) $asOfYesterday->first()->remaining)->toBe(1000000.0)
        ->and($svc->calculateOverdue(['as_of_date' => $yesterday])['receivables'])->toBe(1000000.0);

    $asOfToday = $svc->getReceivableRecords(['as_of_date' => now()->toDateString()]);
    expect($asOfToday->pluck('invoice_id')->all())->toBe([$newer->id]);

    // Hutang: faktur pembelian bertanggal sesudah as-of tidak ikut
    $supplierInv = Invoice::withoutEvents(fn () => Invoice::factory()->create([
        'cabang_id' => $ctx['cabang']->id, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'total' => 300000,
    ]));
    $supplier = \App\Models\Supplier::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    AccountPayable::withoutEvents(fn () => AccountPayable::create([
        'invoice_id' => $supplierInv->id, 'supplier_id' => $supplier->id, 'total' => 300000, 'paid' => 0, 'remaining' => 300000, 'status' => 'Belum Lunas', 'cabang_id' => $ctx['cabang']->id,
    ]));
    expect($svc->getPayableRecords(['as_of_date' => $yesterday]))->toHaveCount(0)
        ->and($svc->getPayableRecords(['as_of_date' => now()->toDateString()]))->toHaveCount(1);
});

it('akun nonaktif yang masih bersaldo tetap tampil di Neraca Saldo dan Neraca; yang nol tidak', function () {
    $ctx = asd24Ctx();
    $inactive = ChartOfAccount::create(['code' => '1199.99', 'name' => 'Piutang Lama Nonaktif', 'type' => 'Asset', 'is_active' => false, 'opening_balance' => 0]);
    ChartOfAccount::create(['code' => '1199.98', 'name' => 'Akun Nonaktif Kosong', 'type' => 'Asset', 'is_active' => false, 'opening_balance' => 0]);
    foreach ([[$inactive->id, 75000, 0], [$ctx['bank']->id, 0, 75000]] as [$coa, $d, $c]) {
        JournalEntry::create(['coa_id' => $coa, 'date' => now()->toDateString(), 'reference' => 'JM-UJI', 'description' => 'Uji akun nonaktif',
            'debit' => $d, 'credit' => $c, 'journal_type' => 'manual', 'cabang_id' => $ctx['cabang']->id]);
    }

    $tb = app(TrialBalanceService::class)->generate(['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->toDateString()]);
    $codes = collect($tb['accounts'] ?? $tb['rows'] ?? [])->pluck('code');
    expect($codes)->toContain('1199.99')->not->toContain('1199.98');

    $bs = json_encode(app(\App\Services\BalanceSheetService::class)->generate(['as_of_date' => now()->toDateString()]));
    expect($bs)->toContain('1199.99')->not->toContain('1199.98');
});

it('saldo awal COA di Buku Besar dan Ringkasan Bisnis hanya ikut di konsolidasi / cabang atribusi', function () {
    $ctx = asd24Ctx();
    $ctx['bank']->forceFill(['opening_balance' => 1000000])->save();
    $other = Cabang::factory()->create(['kode' => 'LAIN-' . strtoupper(substr(uniqid(), -4)), 'nama' => 'Cabang Lain', 'status' => 1]);
    $attributed = \App\Services\BalanceSheetService::openingBalanceCabangId();
    expect($attributed)->not->toBe($other->id);

    $q = ['coa_id' => $ctx['bank']->id, 'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->toDateString()];
    $this->actingAs($ctx['user'])->get(route('keuangan.journal.ledger', $q + ['cabang_id' => $other->id]))->assertOk()->assertViewHas('openingBalance', 0.0);
    $this->get(route('keuangan.journal.ledger', $q + ['cabang_id' => $attributed]))->assertOk()->assertViewHas('openingBalance', 1000000.0);
    $this->get(route('keuangan.journal.ledger', $q))->assertOk()->assertViewHas('openingBalance', 1000000.0);

    $summary = app(\App\Services\Reports\Center\BusinessSummaryReport::class);
    $today = \Carbon\CarbonImmutable::today();
    expect($summary->position($today, $other->id)['cash'])->toBe(0.0)
        ->and($summary->position($today, null)['cash'])->toBe(1000000.0);
});

it('arus kas yang gagal dihitung menampilkan satu alert dengan sebab & solusi, bukan angka nol', function () {
    $ctx = asd24Ctx();
    $this->mock(CashFlowReportService::class, fn ($m) => $m->shouldReceive('generate')->andThrow(new RuntimeException('kolom hilang')));

    $this->actingAs($ctx['user'])->get(route('laporan.financial.cash-flow'))->assertOk()
        ->assertSee('Laporan Arus Kas gagal dihitung')
        ->assertSee('Solusi')
        ->assertDontSee('Saldo kas &amp; bank awal', false);

    $this->get(route('laporan.financial.cash-flow.excel'))->assertRedirect()->assertSessionHas('error');
});

it('batalkan faktur: route, tombol, dan service memakai centang checklist yang sama', function () {
    $ctx = asd24Ctx();
    ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);
    $inv = asd24Invoice($this, $ctx, asd24Sj($this, $ctx));
    AccessDefaults::ensurePermissions();
    $reason = ['reason' => 'Salah tanggal, seharusnya bulan lalu'];

    // Peran tanpa centang Batalkan (Accounting bawaan tidak tercentang): ditolak
    Role::firstOrCreate(['name' => 'Accounting', 'guard_name' => 'web']);
    $accounting = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $accounting->assignRole('Accounting');
    Access::flush();
    $this->actingAs($accounting)->post(route('penjualan.invoices.cancel', $inv), $reason)->assertForbidden();

    // User tanpa peran: ditolak
    $noRole = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $this->actingAs($noRole)->post(route('penjualan.invoices.cancel', $inv), $reason)->assertForbidden();

    // Peran kustom yang dicentang "Batalkan Faktur": boleh (dulu ditolak karena hanya cek nama peran)
    $role = Role::firstOrCreate(['name' => 'Supervisor Penagihan', 'guard_name' => 'web']);
    $role->givePermissionTo([Access::CONFIGURED, Access::PREFIX . 'penjualan.invoices.view', Access::PREFIX . 'penjualan.invoices.cancel']);
    $custom = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $custom->assignRole($role);
    Access::flush();
    $this->actingAs($custom)->post(route('penjualan.invoices.cancel', $inv), $reason)->assertSessionHasNoErrors('cancelInvoice');
    expect($inv->fresh()->status)->toBe(Invoice::STATUS_CANCELLED);

    // Finance Manager (bawaan) tetap boleh
    Role::firstOrCreate(['name' => 'Finance Manager', 'guard_name' => 'web']);
    $fm = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $fm->assignRole('Finance Manager');
    Access::flush();
    expect(\App\Services\SalesInvoiceCancellation::mayCancel($fm))->toBeTrue()
        ->and(\App\Services\SalesInvoiceCancellation::mayCancel($accounting))->toBeFalse();
});

it('giro cair memindahkan nilai lembar giro ke bank; kurang bayar yang dihapus ke Pembulatan tidak ikut ke bank', function () {
    $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(10, 0));
    $ctx = asd24Ctx();
    $giro = ChartOfAccount::firstOrCreate(['code' => '1122'], ['name' => 'Piutang Giro Mundur', 'type' => 'Asset', 'is_active' => true]);
    $round = ChartOfAccount::firstOrCreate(['code' => '9000.02'], ['name' => 'PEMBULATAN', 'type' => 'Expense', 'is_active' => true]);
    $inv = asd24Invoice($this, $ctx, asd24Sj($this, $ctx));
    $due = (float) AccountReceivable::where('invoice_id', $inv->id)->value('remaining');

    // Kurang Rp 1 (dalam toleransi): otomatis dihapus ke Pembulatan, giro yang diterima = sisa tagihan - 1
    $this->actingAs($ctx['user'])->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Giro',
        'coa_id' => $ctx['bank']->id, 'payment_reference' => 'GR-PB-1', 'giro_due_date' => now()->addDays(10)->toDateString(),
        'selected_invoices' => [$inv->id], 'invoice_receipts' => [$inv->id => $due - 1],
    ])->assertSessionHasNoErrors();
    $r = CustomerReceipt::latest('id')->firstOrFail();
    expect(asd24Net(CustomerReceipt::class, $r->id)[$round->id] ?? 0)->toBe(1.0);

    $this->post(route('penjualan.receipts.giro-clear', $r), ['bank_coa_id' => $ctx['bank']->id, 'settle_date' => now()->toDateString()])
        ->assertSessionHasNoErrors();

    $net = asd24Net(CustomerReceipt::class, $r->id);
    expect($net[$giro->id] ?? 0)->toBe(0.0)
        ->and($net[$ctx['bank']->id] ?? 0)->toBe(round($due - 1, 2))
        ->and($net[$round->id] ?? 0)->toBe(1.0);
});

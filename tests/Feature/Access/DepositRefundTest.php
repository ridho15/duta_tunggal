<?php

/**
 * Pengembalian (refund) titip dana customer dengan approval & sinkronisasi sub-ledger + GL:
 * - Skenario 1: salah input -> batal penuh (tetap terjaga, diblokir jika ada pengajuan refund aktif).
 * - Skenario 2: titip 1jt (BCA) -> pakai 500k bayar invoice -> refund 500k via Bank Panin (berbeda).
 * - Skenario 3: titip 1jt (BCA) -> refund penuh 1jt via Bank Panin (atau BCA) pada tanggal refund aktual.
 * - Multi-tranche refund, RBAC, closed period, COD lock, over-refund, invalid COA, idempotensi.
 */

use App\Models\AccountReceivable;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\DepositLog;
use App\Models\DepositRefund;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->ctx = stkContext();
    $this->kas = ChartOfAccount::firstOrCreate(
        ['code' => '1110.01'],
        ['name' => 'Kas Operasional', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]
    );
    $this->bca = ChartOfAccount::updateOrCreate(
        ['code' => '1112.97'],
        ['name' => 'Bank BCA Uji', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]
    );
    $this->panin = ChartOfAccount::updateOrCreate(
        ['code' => '1112.98'],
        ['name' => 'Bank Panin Uji', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]
    );
    $this->arCoa = ChartOfAccount::firstOrCreate(
        ['code' => '1120'],
        ['name' => 'Piutang Dagang', 'type' => 'Asset', 'is_active' => true]
    );
    $this->depAcc = ChartOfAccount::firstOrCreate(
        ['code' => config('coa.customer_deposit')],
        ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]
    );

    $make = function (string $role) {
        $u = User::factory()->create(['cabang_id' => $this->ctx['user']->cabang_id, 'manage_type' => ['all']]);
        $u->assignRole(Role::findByName($role));

        return $u;
    };
    $this->kasir = $make('Kasir');
    $this->finance = $make('Finance Manager');
    Access::flush();

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $this->ctx['customer']->id,
        'payment_date' => now()->subDays(2)->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->bca->id,
        'deposit_amount' => 1000000,
        'payment_reference' => 'TRF-BCA-001',
    ])->assertSessionHasNoErrors();

    $this->deposit = Deposit::where('from_model_type', Customer::class)->sole();
});

$netCoa = fn (int $coaId) => round((float) JournalEntry::where('coa_id', $coaId)->get()->sum(fn ($e) => (float) $e->debit - (float) $e->credit), 2);

it('T-01: kasir ajukan refund penuh 1jt ke Bank Panin, tidak bisa approve sendiri, Finance Manager approve -> GL & sub-ledger nol', function () use ($netCoa) {
    $refundDate = now()->toDateString();

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 1000000,
        'refund_date' => $refundDate,
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'payment_reference' => 'TRF-PANIN-FULL',
        'reason' => 'Customer batal pesan dan minta kembali ke Bank Panin',
    ])->assertSessionHasNoErrors();

    $refund = DepositRefund::sole();
    expect($refund->status)->toBe(DepositRefund::STATUS_PENDING)
        ->and($refund->refund_number)->toStartWith('RFD-')
        ->and((float) $this->deposit->fresh()->remaining_amount)->toBe(1000000.0)
        ->and(JournalEntry::where('source_type', DepositRefund::class)->count())->toBe(0);

    // Kasir tidak bisa menyetujui sendiri
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-approve', $refund))
        ->assertSessionHasErrors('reason');
    expect($refund->fresh()->status)->toBe(DepositRefund::STATUS_PENDING);

    // Saat ada pending refund, pengajuan batal ditolak
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), [
        'reason' => 'Coba batalkan saat refund masih pending',
    ])->assertSessionHasErrors('reason');

    // UI Finance Manager menampilkan status pending dan tombol Setujui refund
    $this->actingAs($this->finance)->get(route('penjualan.receipts.index', ['tab' => 'titip']))
        ->assertOk()
        ->assertSee('Diajukan refund')
        ->assertSee($refund->refund_number)
        ->assertSee('Setujui refund');

    // Finance Manager approve
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-approve', $refund))
        ->assertSessionHasNoErrors();

    $dep = $this->deposit->fresh();
    $refund = $refund->fresh();
    expect($refund->status)->toBe(DepositRefund::STATUS_APPROVED)
        ->and((int) $refund->approved_by)->toBe($this->finance->id)
        ->and($dep->status)->toBe('closed')
        ->and((float) $dep->used_amount)->toBe(1000000.0)
        ->and((float) $dep->remaining_amount)->toBe(0.0)
        ->and(Deposit::availableForCustomer($this->ctx['customer']->id))->toBe(0.0)
        ->and(DepositLog::where('deposit_id', $dep->id)->where('type', 'return')->where('reference_type', DepositRefund::class)->where('reference_id', $refund->id)->count())->toBe(1)
        ->and($netCoa($this->depAcc->id))->toBe(0.0)
        ->and($netCoa($this->bca->id))->toBe(1000000.0)
        ->and($netCoa($this->panin->id))->toBe(-1000000.0);

    // Jurnal memakai tanggal refund aktual (bukan tanggal penerimaan awal 2 hari lalu)
    $jRows = JournalEntry::where('source_type', DepositRefund::class)->where('source_id', $refund->id)->get();
    expect($jRows)->toHaveCount(2)
        ->and($jRows->pluck('date')->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->unique()->all())->toBe([$refundDate]);
});

it('T-02: skenario 2 lengkap — titip 1jt (BCA), pakai 500k bayar invoice, lalu refund sisa 500k ke Bank Panin', function () use ($netCoa) {
    $so = SaleOrder::factory()->create([
        'customer_id' => $this->ctx['customer']->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
        'total_amount' => 500000,
    ]);
    $invoice = Invoice::create([
        'invoice_number' => 'INV-TEST-RFD-01',
        'invoice_date' => now()->subDay()->toDateString(),
        'due_date' => now()->addDays(14)->toDateString(),
        'from_model_type' => SaleOrder::class,
        'from_model_id' => $so->id,
        'sale_order_id' => $so->id,
        'customer_name' => $this->ctx['customer']->name,
        'subtotal' => 500000,
        'total' => 500000,
        'status' => 'sent',
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);
    AccountReceivable::firstOrCreate(
        ['invoice_id' => $invoice->id],
        [
            'customer_id' => $this->ctx['customer']->id,
            'total' => 500000,
            'paid' => 0,
            'remaining' => 500000,
            'status' => 'Belum Lunas',
            'due_date' => now()->addDays(14)->toDateString(),
            'cabang_id' => $this->ctx['user']->cabang_id,
        ]
    );

    // Pakai 500k dari Deposit untuk bayar invoice
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $this->ctx['customer']->id,
        'payment_date' => now()->subDay()->toDateString(),
        'payment_method' => 'Deposit',
        'coa_id' => $this->depAcc->id,
        'selected_invoices' => [$invoice->id],
        'invoice_receipts' => [$invoice->id => 500000],
    ])->assertSessionHasNoErrors();

    expect((float) $this->deposit->fresh()->remaining_amount)->toBe(500000.0)
        ->and((float) $this->deposit->fresh()->used_amount)->toBe(500000.0);

    // Finance Manager langsung memproses refund sisa 500k via Bank Panin
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 500000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'payment_reference' => 'TRF-PANIN-500K',
        'reason' => 'Sisa titip 500rb dikembalikan ke rekening Bank Panin',
    ])->assertSessionHasNoErrors();

    $dep = $this->deposit->fresh();
    expect($dep->status)->toBe('closed')
        ->and((float) $dep->used_amount)->toBe(1000000.0)
        ->and((float) $dep->remaining_amount)->toBe(0.0)
        ->and(Deposit::availableForCustomer($this->ctx['customer']->id))->toBe(0.0)
        ->and($netCoa($this->depAcc->id))->toBe(0.0)
        ->and($netCoa($this->bca->id))->toBe(1000000.0)
        ->and($netCoa($this->panin->id))->toBe(-500000.0);
});

it('T-03: refund bertahap (300k lalu 700k) tetap active di tahap 1 lalu closed di tahap 2', function () use ($netCoa) {
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 300000,
        'refund_date' => now()->subDay()->toDateString(),
        'payment_method' => 'Cash',
        'coa_id' => $this->kas->id,
        'reason' => 'Pengembalian tahap pertama tunai 300 ribu',
    ])->assertSessionHasNoErrors();

    $dep1 = $this->deposit->fresh();
    expect($dep1->status)->toBe('active')
        ->and((float) $dep1->used_amount)->toBe(300000.0)
        ->and((float) $dep1->remaining_amount)->toBe(700000.0)
        ->and($netCoa($this->depAcc->id))->toBe(-700000.0);

    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 700000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Pengembalian tahap kedua sisa 700 ribu via Panin',
    ])->assertSessionHasNoErrors();

    $dep2 = $this->deposit->fresh();
    $refunds = DepositRefund::orderBy('id')->get();
    expect($refunds)->toHaveCount(2)
        ->and($refunds[0]->refund_number)->not->toBe($refunds[1]->refund_number)
        ->and($dep2->status)->toBe('closed')
        ->and((float) $dep2->remaining_amount)->toBe(0.0)
        ->and($netCoa($this->depAcc->id))->toBe(0.0)
        ->and($netCoa($this->kas->id))->toBe(-300000.0)
        ->and($netCoa($this->panin->id))->toBe(-700000.0);
});

it('T-04: negative & adversarial cases — over-refund, pending overlap, COA induk, tanggal mundur, double approve, reject after approve, cancel conflict', function () {
    // 1. Over-refund ditolak
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 1000001,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Mencoba refund melebihi saldo titip dana',
    ])->assertSessionHasErrors('amount');

    // 2. Tanggal sebelum tanggal terima ditolak
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 100000,
        'refund_date' => now()->subDays(5)->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Mencoba refund sebelum dana diterima',
    ])->assertSessionHasErrors('refund_date');

    // 3. Alasan < 10 karakter ditolak
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 100000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Pendek',
    ])->assertSessionHasErrors('reason');

    // 4. Akun COA induk / bukan bank ditolak
    $parentCoa = ChartOfAccount::firstOrCreate(
        ['code' => '1112'],
        ['name' => 'Bank Induk Uji', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => false]
    );
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 100000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $parentCoa->id,
        'reason' => 'Mencoba refund ke akun induk non kas bank',
    ])->assertSessionHasErrors('coa_id');

    // 5. Pending refund 600k lalu ajukan lagi 500k (total 1.1jt > 1jt) ditolak
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 600000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Pengajuan refund pertama sebesar 600 ribu',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 500000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Pengajuan refund kedua melebihi saldo bebas',
    ])->assertSessionHasErrors('amount');

    // 6. Tolak pengajuan -> saldo bebas kembali penuh
    $refund = DepositRefund::sole();
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-reject', $refund), [
        'rejection_reason' => 'Nomor rekening belum dikonfirmasi',
    ])->assertSessionHasNoErrors();
    expect($refund->fresh()->status)->toBe(DepositRefund::STATUS_REJECTED);

    // 7. Approve baru langsung oleh finance, lalu double-approve & reject-after-approve ditolak
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 1000000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Refund penuh setelah rekening dikonfirmasi',
    ])->assertSessionHasNoErrors();

    $approved = DepositRefund::where('status', DepositRefund::STATUS_APPROVED)->sole();
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-approve', $approved))
        ->assertSessionHasErrors('reason');
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-reject', $approved))
        ->assertSessionHasErrors('reason');
    expect($approved->fresh()->status)->toBe(DepositRefund::STATUS_APPROVED);
});

it('T-04b: refund ditolak bila periode akuntansi tanggal refund sudah ditutup', function () {
    $closedDate = now()->subDay()->toDateString();
    AccountingPeriod::create([
        'period_start' => $closedDate,
        'period_end' => $closedDate,
        'status' => 'closed',
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 250000,
        'refund_date' => $closedDate,
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Mencoba refund pada tanggal periode tutup buku',
    ])->assertSessionHasErrors();

    expect(DepositRefund::count())->toBe(0)
        ->and((float) $this->deposit->fresh()->remaining_amount)->toBe(1000000.0);
});

it('T-04c: refund ditolak bila dana sedang dipesan SO COD (cod_deposit_lock aktif)', function () {
    config()->set('sales.controls.cod_deposit_lock', true);
    $this->deposit->depositLog()->create([
        'type' => 'reserve',
        'reference_type' => SaleOrder::class,
        'reference_id' => 999,
        'amount' => 800000,
        'note' => 'Cadangan COD SO uji',
        'created_by' => $this->kasir->id,
    ]);

    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 300000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Mencoba refund melebihi dana bebas COD',
    ])->assertSessionHasErrors('amount');

    // Nominal 200k (sesuai sisa bebas) masih diizinkan
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 200000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Refund sisa bebas 200 ribu di luar cadangan COD',
    ])->assertSessionHasNoErrors();

    expect((float) $this->deposit->fresh()->remaining_amount)->toBe(800000.0);
});

it('T-04d: refund ditolak bila titip dana sedang diajukan batal', function () {
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), [
        'reason' => 'Salah metode, seharusnya Kas Tunai',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-refund-request', $this->deposit), [
        'amount' => 500000,
        'refund_date' => now()->toDateString(),
        'payment_method' => 'Transfer',
        'coa_id' => $this->panin->id,
        'reason' => 'Coba refund saat batal sedang diajukan',
    ])->assertSessionHasErrors('reason');

    expect(DepositRefund::count())->toBe(0);
});

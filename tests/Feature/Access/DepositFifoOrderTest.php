<?php

/**
 * FIFO pemotongan saldo titip dana customer mengikuti tanggal bayar/terima aktual (`payment_date`),
 * bukan sekadar urutan input (`created_at`/`id`). Jika `payment_date` NULL (data lama), jatuh ke DATE(created_at).
 */

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\DepositLog;
use App\Models\Invoice;
use App\Models\SaleOrder;
use App\Models\User;
use App\Services\SaleOrderCashierVerification;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->ctx = stkContext();
    $this->bank = ChartOfAccount::updateOrCreate(
        ['code' => '1112.97'],
        ['name' => 'Bank BCA Uji', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]
    );
    $this->depAcc = ChartOfAccount::firstOrCreate(
        ['code' => config('coa.customer_deposit')],
        ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]
    );
    $this->kasir = User::factory()->create(['cabang_id' => $this->ctx['user']->cabang_id, 'manage_type' => ['all']]);
    $this->kasir->assignRole(Role::findByName('Kasir'));
    Access::flush();

    $this->makeInvoice = function (Customer $customer, float $amount, string $num) {
        $so = SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'cabang_id' => $this->ctx['user']->cabang_id,
            'total_amount' => $amount,
        ]);
        $inv = Invoice::create([
            'invoice_number' => $num,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(),
            'from_model_type' => SaleOrder::class,
            'from_model_id' => $so->id,
            'sale_order_id' => $so->id,
            'customer_name' => $customer->name,
            'subtotal' => $amount,
            'total' => $amount,
            'status' => 'sent',
            'cabang_id' => $this->ctx['user']->cabang_id,
        ]);
        AccountReceivable::firstOrCreate(
            ['invoice_id' => $inv->id],
            [
                'customer_id' => $customer->id,
                'total' => $amount,
                'paid' => 0,
                'remaining' => $amount,
                'status' => 'Belum Lunas',
                'due_date' => now()->addDays(14)->toDateString(),
                'cabang_id' => $this->ctx['user']->cabang_id,
            ]
        );

        return $inv;
    };
});

it('FIFO payment_date: titipan backdate (input belakangan, tanggal bayar lebih lama) terpotong lebih dulu & tidak lintas customer', function () {
    $custA = $this->ctx['customer'];
    $custB = Customer::factory()->create(['cabang_id' => $this->ctx['user']->cabang_id]);

    // Input #1: Customer A, payment_date = 2026-12-08 (lebih baru, tapi id/created_at lebih kecil)
    $depNew = Deposit::create([
        'deposit_number' => 'DEP-FIFO-NEW',
        'from_model_type' => Customer::class,
        'from_model_id' => $custA->id,
        'amount' => 500000,
        'used_amount' => 0,
        'remaining_amount' => 500000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-08',
        'payment_method' => 'Transfer',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    // Input #2: Customer A, payment_date = 2026-12-05 (backdate: lebih lama, tapi id/created_at lebih besar)
    $depOld = Deposit::create([
        'deposit_number' => 'DEP-FIFO-OLD',
        'from_model_type' => Customer::class,
        'from_model_id' => $custA->id,
        'amount' => 300000,
        'used_amount' => 0,
        'remaining_amount' => 300000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-05',
        'payment_method' => 'Transfer',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    // Customer B punya titipan jauh lebih lama (2026-12-01) — tidak boleh ikut terpotong saat A membayar
    $depCustB = Deposit::create([
        'deposit_number' => 'DEP-FIFO-CUSTB',
        'from_model_type' => Customer::class,
        'from_model_id' => $custB->id,
        'amount' => 500000,
        'used_amount' => 0,
        'remaining_amount' => 500000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-01',
        'payment_method' => 'Transfer',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    $inv = ($this->makeInvoice)($custA, 400000, 'INV-FIFO-A1');
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $custA->id,
        'payment_date' => '2026-12-10',
        'payment_method' => 'Deposit',
        'coa_id' => $this->depAcc->id,
        'selected_invoices' => [$inv->id],
        'invoice_receipts' => [$inv->id => 400000],
    ])->assertSessionHasNoErrors();

    // depOld (2026-12-05, 300k) habis dulu -> closed; sisa 100k diambil dari depNew (2026-12-08) -> 400k active; Customer B utuh
    expect($depOld->fresh()->status)->toBe('closed')
        ->and((float) $depOld->fresh()->used_amount)->toBe(300000.0)
        ->and((float) $depOld->fresh()->remaining_amount)->toBe(0.0)
        ->and($depNew->fresh()->status)->toBe('active')
        ->and((float) $depNew->fresh()->used_amount)->toBe(100000.0)
        ->and((float) $depNew->fresh()->remaining_amount)->toBe(400000.0)
        ->and((float) $depCustB->fresh()->remaining_amount)->toBe(500000.0)
        ->and((float) DepositLog::where('deposit_id', $depOld->id)->where('type', 'use')->sum('amount'))->toBe(300000.0)
        ->and((float) DepositLog::where('deposit_id', $depNew->id)->where('type', 'use')->sum('amount'))->toBe(100000.0);
});

it('FIFO COALESCE: payment_date NULL jatuh ke DATE(created_at), tidak mendahului titipan bertanggal lebih lama', function () {
    $cust = $this->ctx['customer'];

    // Titipan lama bertanggal 2026-12-02 (diinput belakangan)
    $depDatedOld = Deposit::create([
        'deposit_number' => 'DEP-FIFO-DATED',
        'from_model_type' => Customer::class,
        'from_model_id' => $cust->id,
        'amount' => 250000,
        'used_amount' => 0,
        'remaining_amount' => 250000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-02',
        'payment_method' => 'Transfer',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    // Titipan tanpa payment_date (NULL), dibuat hari ini
    $depNull = Deposit::create([
        'deposit_number' => 'DEP-FIFO-NULL',
        'from_model_type' => Customer::class,
        'from_model_id' => $cust->id,
        'amount' => 250000,
        'used_amount' => 0,
        'remaining_amount' => 250000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => null,
        'payment_method' => 'Transfer',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    $inv = ($this->makeInvoice)($cust, 200000, 'INV-FIFO-NULL1');
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $cust->id,
        'payment_date' => now()->toDateString(),
        'payment_method' => 'Deposit',
        'coa_id' => $this->depAcc->id,
        'selected_invoices' => [$inv->id],
        'invoice_receipts' => [$inv->id => 200000],
    ])->assertSessionHasNoErrors();

    expect((float) $depDatedOld->fresh()->remaining_amount)->toBe(50000.0)
        ->and((float) $depNull->fresh()->remaining_amount)->toBe(250000.0);
});

it('SaleOrderCashierVerification activeDeposits juga mengikuti FIFO payment_date', function () {
    $cust = $this->ctx['customer'];
    $so = SaleOrder::factory()->create([
        'customer_id' => $cust->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
        'total_amount' => 200000,
    ]);

    $depLater = Deposit::create([
        'deposit_number' => 'DEP-COD-LATER',
        'from_model_type' => Customer::class,
        'from_model_id' => $cust->id,
        'amount' => 200000,
        'used_amount' => 0,
        'remaining_amount' => 200000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-10',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);
    $depEarlier = Deposit::create([
        'deposit_number' => 'DEP-COD-EARLIER',
        'from_model_type' => Customer::class,
        'from_model_id' => $cust->id,
        'amount' => 200000,
        'used_amount' => 0,
        'remaining_amount' => 200000,
        'coa_id' => $this->depAcc->id,
        'payment_coa_id' => $this->bank->id,
        'payment_date' => '2026-12-03',
        'status' => 'active',
        'created_by' => $this->kasir->id,
        'cabang_id' => $this->ctx['user']->cabang_id,
    ]);

    $svc = app(SaleOrderCashierVerification::class);
    $method = new ReflectionMethod($svc, 'activeDeposits');
    $ordered = $method->invoke($svc, $so);

    expect($ordered->pluck('deposit_number')->all())->toBe(['DEP-COD-EARLIER', 'DEP-COD-LATER']);
});

<?php

/**
 * Ko Handy 16 Des 2026: selisih bayar kecil (transfer dibulatkan, selisih Rp 1-200, selisih ongkir) diselesaikan ke
 * akun 9000.02 Pembulatan lewat centang "Selesaikan selisih ke Pembulatan". Batas per invoice diatur Owner (awal Rp 100.000).
 */

use App\Models\AccountReceivable;
use App\Models\AppSetting;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SuratJalan;
use App\Services\CustomerReceiptAllocator;
use App\Services\CustomerReceiptCancellation;
use Illuminate\Support\Facades\DB;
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
    $this->due = (float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining');
});

function rrGl(string $code): float
{
    return round((float) JournalEntry::withoutGlobalScopes()->join('chart_of_accounts as c', 'c.id', '=', 'journal_entries.coa_id')
        ->whereNull('journal_entries.deleted_at')->where('c.code', $code)->sum(DB::raw('journal_entries.debit - journal_entries.credit')), 2);
}

function rrPay($test, float $amount, array $extra = [])
{
    return $test->post(route('penjualan.receipts.store'), array_merge([
        'customer_id' => $test->ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $test->ctx['kas']->id, 'selected_invoices' => [$test->inv->id], 'invoice_receipts' => [$test->inv->id => $amount],
    ], $extra));
}

it('kurang bayar Rp 200 dicentang: invoice lunas, kas = uang diterima, Rp 200 jadi biaya Pembulatan', function () {
    $before = rrGl('9000.02');
    rrPay($this, $this->due - 200, ['settle_difference' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');

    expect(rrGl('1111.01'))->toBe($this->due - 200)
        ->and(rrGl('9000.02') - $before)->toBe(200.0)
        ->and((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(0.0)
        ->and($this->inv->fresh()->status)->toBe(Invoice::STATUS_PAID);
});

it('lebih bayar Rp 500 (transfer dibulatkan) dicentang: kas penuh, Rp 500 jadi pendapatan Pembulatan, tidak jadi titipan', function () {
    $before = rrGl('9000.02');
    $deposits = Deposit::count();
    rrPay($this, $this->due + 500, ['settle_difference' => 1])->assertSessionHasNoErrors();

    $receipt = CustomerReceipt::latest('id')->first();
    expect(rrGl('1111.01'))->toBe($this->due + 500)
        ->and(rrGl('9000.02') - $before)->toBe(-500.0)
        ->and((float) $receipt->total_payment)->toBe($this->due)
        ->and(Deposit::count())->toBe($deposits)
        ->and((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(0.0);
    $debit = JournalEntry::where('source_type', CustomerReceipt::class)->where('source_id', $receipt->id)->sum('debit');
    $credit = JournalEntry::where('source_type', CustomerReceipt::class)->where('source_id', $receipt->id)->sum('credit');
    expect(round((float) $debit, 2))->toBe(round((float) $credit, 2));
});

it('tanpa centang: kurang bayar tetap jadi sisa tagihan, lebih bayar tetap ditolak kecuali jadi titipan', function () {
    rrPay($this, $this->due - 200)->assertSessionHasNoErrors();
    expect((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(200.0);

    rrPay($this, 700)->assertSessionHasErrors('total_payment');
});

it('di atas batas Owner: kurang bayar tetap sisa tagihan, lebih bayar wajib titipan', function () {
    AppSetting::set(CustomerReceiptAllocator::LIMIT_SETTING, '1000');
    rrPay($this, $this->due - 5000, ['settle_difference' => 1])->assertSessionHasNoErrors();
    expect((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(5000.0);

    rrPay($this, 8000, ['settle_difference' => 1])->assertSessionHasErrors('total_payment');
    rrPay($this, 8000, ['settle_difference' => 1, 'overpayment_as_deposit' => 1])->assertSessionHasNoErrors();
    expect((float) Deposit::latest('id')->value('amount'))->toBe(3000.0);
});

it('membatalkan penerimaan lebih bayar mengembalikan piutang penuh dan membalik Pembulatan', function () {
    $before = rrGl('9000.02');
    rrPay($this, $this->due + 500, ['settle_difference' => 1])->assertSessionHasNoErrors();

    app(CustomerReceiptCancellation::class)->cancel(CustomerReceipt::latest('id')->first(), 'Salah pilih customer, uang dikembalikan', $this->ctx['user']);

    expect((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe($this->due)
        ->and(rrGl('9000.02'))->toBe($before)
        ->and(rrGl('1111.01'))->toBe(0.0);
});

it('selisih ke Pembulatan ditolak untuk giro', function () {
    expect(fn () => app(CustomerReceiptAllocator::class)->plan($this->ctx['customer']->id, [$this->inv->id => $this->due - 200], 'Giro', false, null, $this->ctx['user'], true))
        ->toThrow(\Illuminate\Validation\ValidationException::class, 'hanya untuk pembayaran tunai / transfer');
});

it('Owner mengubah batas selisih di Aturan Persetujuan', function () {
    $this->get(route('settings.approval-rules.index'))->assertOk()->assertSee('Selisih pembayaran ke Pembulatan')->assertSee('value="100000"', false);
    $this->put(route('settings.approval-rules.receipt-rounding'), ['rounding_limit' => '25.000'])->assertSessionHas('success');
    expect(CustomerReceiptAllocator::roundingLimit())->toBe(25000.0);
});


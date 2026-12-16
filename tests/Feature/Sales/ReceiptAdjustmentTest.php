<?php

/**
 * Ko Handy 16 Des 2026: potongan saat Terima Pembayaran (biaya admin bank, PPh 23/22 dipotong customer, potongan penjualan)
 * ikut melunasi invoice dan dijurnal Debit ke akun jenisnya. No. Bukti Potong boleh diisi belakangan.
 */

use App\Models\AccountReceivable;
use App\Models\AppSetting;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptItem;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SuratJalan;
use App\Models\User;
use App\Services\CustomerReceiptAllocator;
use App\Services\CustomerReceiptCancellation;
use App\Services\ReceiptAdjustments;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(10, 0));
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['kas'] = ChartOfAccount::firstOrCreate(['code' => '1111.01'], ['name' => 'Kas Kecil', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    ChartOfAccount::firstOrCreate(['code' => '2160.04'], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    ChartOfAccount::firstOrCreate(['code' => '9000.02'], ['name' => 'PEMBULATAN', 'type' => 'Expense', 'is_active' => true]);
    foreach (['8000.01' => ['BIAYA ADMINISTRASI BANK', 'Expense'], '1170.03' => ['PPH 23', 'Asset'], '1170.02' => ['PPH 22', 'Asset'], '4110.10' => ['POTONGAN PENJUALAN', 'Revenue']] as $code => [$name, $type]) {
        ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_active' => true]);
    }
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

function raGl(string $code): float
{
    return round((float) JournalEntry::withoutGlobalScopes()->join('chart_of_accounts as c', 'c.id', '=', 'journal_entries.coa_id')
        ->whereNull('journal_entries.deleted_at')->where('c.code', $code)->sum(DB::raw('journal_entries.debit - journal_entries.credit')), 2);
}

function raPay($test, float $cash, array $adjustments, array $extra = [])
{
    return $test->post(route('penjualan.receipts.store'), array_merge([
        'customer_id' => $test->ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $test->ctx['kas']->id, 'selected_invoices' => [$test->inv->id], 'invoice_receipts' => [$test->inv->id => $cash],
        'adjustments' => array_map(fn ($a) => array_merge(['invoice_id' => $test->inv->id], $a), $adjustments),
    ], $extra));
}

it('PPh 23 dipotong customer: invoice lunas, kas = uang diterima, PPh 23 jadi pajak dibayar di muka', function () {
    $pph = round($this->due * 0.02, 2);
    raPay($this, $this->due - $pph, [['type' => 'pph23', 'amount' => $pph]])->assertSessionHasNoErrors()->assertSessionHas('success');

    $receipt = CustomerReceipt::latest('id')->first();
    expect(raGl('1111.01'))->toBe(round($this->due - $pph, 2))
        ->and(raGl('1170.03'))->toBe($pph)
        ->and((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(0.0)
        ->and($this->inv->fresh()->status)->toBe(Invoice::STATUS_PAID)
        ->and((float) $receipt->total_payment)->toBe($this->due);
    $journal = JournalEntry::where('source_type', CustomerReceipt::class)->where('source_id', $receipt->id);
    expect(round((float) (clone $journal)->sum('debit'), 2))->toBe(round((float) (clone $journal)->sum('credit'), 2));
});

it('No. Bukti Potong boleh kosong lalu diisi belakangan dari detail penerimaan', function () {
    raPay($this, $this->due - 2000, [['type' => 'pph23', 'amount' => 2000]])->assertSessionHasNoErrors();
    $receipt = CustomerReceipt::latest('id')->first();
    $line = CustomerReceiptItem::where('customer_receipt_id', $receipt->id)->where('method', 'PPh 23 dipotong customer')->firstOrFail();
    expect($line->reference)->toBeNull();

    $this->get(route('penjualan.receipts.show', $receipt->id))->assertOk()->assertSee('Bukti potong belum diisi');
    $this->patch(route('penjualan.receipts.withholding-reference', [$receipt->id, $line->id]), ['reference' => 'BP-2026-00077'])
        ->assertSessionHas('success');
    expect($line->fresh()->reference)->toBe('BP-2026-00077');
    $this->get(route('penjualan.receipts.show', $receipt->id))->assertSee('Bukti potong: BP-2026-00077');

    $cash = CustomerReceiptItem::where('customer_receipt_id', $receipt->id)->where('method', 'Cash')->firstOrFail();
    $this->patch(route('penjualan.receipts.withholding-reference', [$receipt->id, $cash->id]), ['reference' => 'X'])->assertStatus(422);
});

it('beberapa potongan sekaligus: PPh 22 dan biaya admin bank masuk akun masing-masing', function () {
    raPay($this, $this->due - 1500 - 6500, [['type' => 'pph22', 'amount' => 1500, 'reference' => 'BP-22-01'], ['type' => 'admin_bank', 'amount' => 6500]])
        ->assertSessionHasNoErrors();

    expect(raGl('1170.02'))->toBe(1500.0)
        ->and(raGl('8000.01'))->toBe(6500.0)
        ->and(raGl('1111.01'))->toBe(round($this->due - 8000, 2))
        ->and((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe(0.0)
        ->and(CustomerReceiptItem::where('method', 'PPh 22 dipotong customer')->value('reference'))->toBe('BP-22-01');
});

it('biaya admin bank di atas batas Owner ditolak; potongan melebihi sisa tagihan ditolak', function () {
    AppSetting::set(CustomerReceiptAllocator::LIMIT_SETTING, '5000');
    raPay($this, $this->due - 6500, [['type' => 'admin_bank', 'amount' => 6500]])->assertSessionHasErrors('adjustments');

    raPay($this, 0, [['type' => 'pph23', 'amount' => $this->due + 10]])->assertSessionHasErrors('adjustments');
    expect((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe($this->due);
});

it('potongan penjualan hanya untuk Owner / Finance Manager; potongan ditolak untuk giro', function () {
    $kasir = User::factory()->create(['cabang_id' => $this->ctx['cabang']->id]);
    expect(fn () => ReceiptAdjustments::normalize([['invoice_id' => $this->inv->id, 'type' => 'sales_discount', 'amount' => 1000]], [$this->inv->id], 'Cash', $kasir))
        ->toThrow(ValidationException::class, 'hanya boleh dicatat Owner atau Finance Manager');
    expect(ReceiptAdjustments::normalize([['invoice_id' => $this->inv->id, 'type' => 'sales_discount', 'amount' => 1000]], [$this->inv->id], 'Cash', $this->ctx['user']))
        ->toHaveKey($this->inv->id);
    expect(fn () => ReceiptAdjustments::normalize([['invoice_id' => $this->inv->id, 'type' => 'pph23', 'amount' => 1000]], [$this->inv->id], 'Giro', $this->ctx['user']))
        ->toThrow(ValidationException::class, 'hanya untuk pembayaran tunai / transfer');
});

it('membatalkan penerimaan berpotongan mengembalikan piutang penuh dan membalik akun PPh', function () {
    raPay($this, $this->due - 2000, [['type' => 'pph23', 'amount' => 2000]])->assertSessionHasNoErrors();
    app(CustomerReceiptCancellation::class)->cancel(CustomerReceipt::latest('id')->first(), 'Customer salah transfer, dana dikembalikan', $this->ctx['user']);

    expect((float) AccountReceivable::where('invoice_id', $this->inv->id)->value('remaining'))->toBe($this->due)
        ->and(raGl('1170.03'))->toBe(0.0)
        ->and(raGl('1111.01'))->toBe(0.0);
});


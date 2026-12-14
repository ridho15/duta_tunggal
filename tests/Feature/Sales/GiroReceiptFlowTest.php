<?php

/**
 * Giro / cek mundur (Ko Handy 14 Des 2026): terima → Dr 1122 / Cr Piutang (tagihan lunas, tetap menyedot plafon);
 * cair → Dr Bank / Cr 1122; tolak → tagihan dibuka lagi, biaya tolak jadi beban perusahaan.
 */

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\JournalEntry;
use App\Services\CreditExposure;
use Spatie\Permission\Models\Role;

function giroSetup($test): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $ctx['bank'] = ChartOfAccount::firstOrCreate(['code' => '1112.01'], ['name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $ctx['giro'] = ChartOfAccount::firstOrCreate(['code' => '1122'], ['name' => 'Piutang Giro Mundur', 'type' => 'Asset', 'is_active' => true]);
    $ctx['fee'] = ChartOfAccount::firstOrCreate(['code' => '8000.01'], ['name' => 'Biaya Administrasi Bank', 'type' => 'Expense', 'is_active' => true]);
    ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 2000000]);
    $ctx['invoice'] = ctlInvoiceWithAr($ctx, $so, 2000000);

    $test->actingAs($ctx['user'])->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Giro',
        'coa_id' => $ctx['bank']->id, 'payment_reference' => 'GR-778899', 'bank_name' => 'Mandiri',
        'giro_due_date' => now()->addDays(30)->toDateString(),
        'selected_invoices' => [$ctx['invoice']->id], 'invoice_receipts' => [$ctx['invoice']->id => 2000000],
    ])->assertSessionHasNoErrors();
    $ctx['receipt'] = CustomerReceipt::latest('id')->firstOrFail();

    return $ctx;
}

function giroNet(int $receiptId, int $coaId): float
{
    $q = JournalEntry::withoutGlobalScopes()->where('source_type', CustomerReceipt::class)->where('source_id', $receiptId)->where('coa_id', $coaId);

    return round((float) $q->sum('debit') - (float) $q->sum('credit'), 2);
}

it('terima giro: piutang lunas, dana di 1122 (bukan bank), tetap menyedot plafon; lalu cair ke bank', function () {
    $ctx = giroSetup($this);
    $r = $ctx['receipt'];

    expect($r->giro_status)->toBe('pending')
        ->and((float) AccountReceivable::where('invoice_id', $ctx['invoice']->id)->value('remaining'))->toBe(0.0)
        ->and(giroNet($r->id, $ctx['giro']->id))->toBe(2000000.0)
        ->and(giroNet($r->id, $ctx['bank']->id))->toBe(0.0)
        ->and(app(CreditExposure::class)->receivables($ctx['customer']))->toBe(2000000.0);

    $this->get(route('penjualan.receipts.giro'))->assertOk()->assertSee('GR-778899')->assertSee('Cairkan');

    $this->post(route('penjualan.receipts.giro-clear', $r), ['bank_coa_id' => $ctx['bank']->id, 'settle_date' => now()->toDateString()])
        ->assertSessionHasNoErrors();

    $r->refresh();
    expect($r->giro_status)->toBe('cleared')
        ->and(giroNet($r->id, $ctx['giro']->id))->toBe(0.0)
        ->and(giroNet($r->id, $ctx['bank']->id))->toBe(2000000.0)
        ->and(app(CreditExposure::class)->receivables($ctx['customer']))->toBe(0.0);
});

it('giro ditolak: tagihan dibuka lagi, 1122 nol, biaya tolak jadi beban perusahaan', function () {
    $ctx = giroSetup($this);
    $r = $ctx['receipt'];

    $this->post(route('penjualan.receipts.giro-bounce', $r), [
        'reason' => 'Saldo tidak cukup', 'fee' => 25000, 'bank_coa_id' => $ctx['bank']->id, 'settle_date' => now()->toDateString(),
    ])->assertSessionHasNoErrors();

    $r->refresh();
    expect($r->giro_status)->toBe('bounced')
        ->and(strtolower($r->status))->toBe('cancelled')
        ->and((float) AccountReceivable::where('invoice_id', $ctx['invoice']->id)->value('remaining'))->toBe(2000000.0)
        ->and(giroNet($r->id, $ctx['giro']->id))->toBe(0.0)
        ->and(giroNet($r->id, $ctx['fee']->id))->toBe(25000.0)
        ->and(giroNet($r->id, $ctx['bank']->id))->toBe(-25000.0)
        ->and(app(CreditExposure::class)->receivables($ctx['customer']))->toBe(2000000.0);
});

it('giro wajib jatuh tempo dan tidak boleh melebihi alokasi', function () {
    $ctx = giroSetup($this);
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 500000]);
    $inv = ctlInvoiceWithAr($ctx, $so, 500000);

    $this->post(route('penjualan.receipts.store'), [
        'customer_id' => $ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Giro',
        'coa_id' => $ctx['bank']->id, 'payment_reference' => 'GR-1',
        'selected_invoices' => [$inv->id], 'invoice_receipts' => [$inv->id => 500000],
    ])->assertSessionHasErrors('giro_due_date');
});

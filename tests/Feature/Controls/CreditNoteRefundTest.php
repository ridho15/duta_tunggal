<?php

/**
 * Ko Handy 5 Des 2026: kelebihan Nota Kredit di atas sisa piutang wajib dipilih saat terbit:
 * "Kembalikan uang" (Cr kas/bank, tanpa deposit) atau "Jadikan saldo customer" (Cr Deposit Customer, perilaku lama).
 */

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\Deposit;
use App\Models\DepositLog;
use App\Models\JournalEntry;
use App\Services\CreditNoteService;
use App\Services\ImpactPreview;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Uji mekanisme versi penuh (akun Retur Penjualan); mode net sales punya tes sendiri.
    config(['sales.controls.credit_notes' => true, 'sales.controls.net_sales_same_period_return' => false]);
});

/** Invoice LUNAS 12 × 100.000 + PPN 11% dan draf retur 3 pcs (333.000, seluruhnya kelebihan). */
function rfDraft(): array
{
    $ctx = stkContext();
    $user = ctlUser($ctx, 'Finance Manager', ['view any credit note', 'view credit note', 'create credit note', 'approve credit note']);
    [$invoice, $item] = ctlCreditInvoice($ctx, status: 'paid');
    $cn = app(CreditNoteService::class)->draft($invoice, CreditNote::TYPE_RETURN, [$item->id => 3], 'Barang rusak dikembalikan customer', actor: $user);

    return [$ctx, $user, $invoice, $cn];
}

function rfCoa(string $code): int
{
    return (int) ChartOfAccount::where('code', $code)->value('id');
}

function rfEntries(CreditNote $cn): \Illuminate\Support\Collection
{
    return JournalEntry::where('source_type', CreditNote::class)->where('source_id', $cn->id)->get();
}

it('Kembalikan uang: Cr kas/bank, tanpa deposit; detail menampilkan akun dan catatan', function () {
    [$ctx, $user, $invoice, $cn] = rfDraft();
    $bank = rfCoa('1112.01');

    $this->actingAs($user)->post(route('penjualan.credit-notes.issue', $cn), [
        'excess_settlement' => 'refund', 'refund_coa_id' => $bank, 'refund_note' => 'Transfer BCA 05/12',
    ])->assertRedirect(route('penjualan.credit-notes.show', $cn))->assertSessionHasNoErrors();

    $cn->refresh();
    $entries = rfEntries($cn);
    $ar = AccountReceivable::where('invoice_id', $invoice->id)->first();

    expect($cn->status)->toBe('issued')->and($cn->excess_settlement)->toBe('refund')->and($cn->refund_coa_id)->toBe($bank)
        ->and((float) $cn->applied_to_refund)->toBe(333000.0)->and((float) $cn->applied_to_deposit)->toBe(0.0)->and($cn->refund_note)->toBe('Transfer BCA 05/12')
        ->and((float) $entries->where('coa_id', rfCoa('4120.10'))->sum('debit'))->toBe(300000.0)
        ->and((float) $entries->where('coa_id', rfCoa('2120.06'))->sum('debit'))->toBe(33000.0)
        ->and((float) $entries->where('coa_id', $bank)->sum('credit'))->toBe(333000.0)
        ->and($entries->where('coa_id', rfCoa('2160.04'))->count())->toBe(0)
        ->and((float) $entries->sum('debit'))->toBe((float) $entries->sum('credit'))
        ->and(Deposit::where('from_model_id', $ctx['customer']->id)->exists())->toBeFalse()
        ->and((float) $ar->total)->toBe(999000.0)->and((float) $ar->paid)->toBe(999000.0)->and((float) $ar->remaining)->toBe(0.0);

    $this->actingAs($user)->get(route('penjualan.credit-notes.show', $cn))->assertOk()
        ->assertSee('Uang Dikembalikan')->assertSee('1112.01')->assertSee('Transfer BCA 05/12');
    $this->actingAs($user)->get(route('penjualan.credit-notes.pdf', $cn))->assertOk();
});

it('Jadikan saldo customer: Cr Deposit Customer + log deposit (perilaku lama), pilihan tersimpan', function () {
    [$ctx, $user, $invoice, $cn] = rfDraft();

    $this->actingAs($user)->post(route('penjualan.credit-notes.issue', $cn), ['excess_settlement' => 'deposit', 'refund_coa_id' => rfCoa('1112.01')])
        ->assertSessionHasNoErrors();

    $cn->refresh();
    $deposit = Deposit::where('from_model_type', \App\Models\Customer::class)->where('from_model_id', $ctx['customer']->id)->first();

    expect($cn->excess_settlement)->toBe('deposit')->and($cn->refund_coa_id)->toBeNull()->and((float) $cn->applied_to_refund)->toBe(0.0)
        ->and((float) $cn->applied_to_deposit)->toBe(333000.0)->and((float) $deposit->remaining_amount)->toBe(333000.0)
        ->and((float) rfEntries($cn)->where('coa_id', rfCoa('2160.04'))->sum('credit'))->toBe(333000.0)
        ->and(rfEntries($cn)->where('coa_id', rfCoa('1112.01'))->count())->toBe(0);
});

it('validasi: pilihan wajib bila ada kelebihan, refund wajib akun kas/bank, akun non kas/bank dan pilihan asing ditolak', function () {
    [$ctx, $user, $invoice, $cn] = rfDraft();
    $url = route('penjualan.credit-notes.issue', $cn);

    $this->actingAs($user)->from(route('penjualan.credit-notes.show', $cn))->post($url, [])->assertSessionHasErrors('excess_settlement');
    $this->actingAs($user)->post($url, ['excess_settlement' => 'refund'])->assertSessionHasErrors('refund_coa_id');
    $this->actingAs($user)->post($url, ['excess_settlement' => 'refund', 'refund_coa_id' => rfCoa('2160.04')])->assertSessionHasErrors('refund_coa_id');
    $this->actingAs($user)->post($url, ['excess_settlement' => 'tunai'])->assertSessionHasErrors('excess_settlement');

    expect($cn->fresh()->status)->toBe('draft')->and(rfEntries($cn))->toHaveCount(0);

    // Halaman detail membuka modal lagi dengan pilihan + pesan
    $this->actingAs($user)->post($url, ['excess_settlement' => 'refund']);
    $this->actingAs($user)->get(route('penjualan.credit-notes.show', $cn))->assertOk()
        ->assertSee('Kembalikan uang')->assertSee('Jadikan saldo customer')->assertSee('Dibayar dari kas/bank');
});

it('tanpa kelebihan (invoice belum dibayar): pilihan diabaikan, seluruhnya mengurangi piutang', function () {
    $ctx = stkContext();
    $user = ctlUser($ctx, 'Finance Manager', ['view any credit note', 'view credit note', 'create credit note', 'approve credit note']);
    [$invoice, $item] = ctlCreditInvoice($ctx);
    $cn = app(CreditNoteService::class)->draft($invoice, CreditNote::TYPE_RETURN, [$item->id => 3], 'Barang rusak dikembalikan customer', actor: $user);

    $this->actingAs($user)->post(route('penjualan.credit-notes.issue', $cn), [])->assertSessionHasNoErrors();

    $cn->refresh();
    expect($cn->status)->toBe('issued')->and($cn->excess_settlement)->toBeNull()->and((float) $cn->applied_to_ar)->toBe(333000.0)
        ->and((float) $cn->applied_to_refund)->toBe(0.0)->and((float) $cn->applied_to_deposit)->toBe(0.0);
});

it('void Nota Kredit refund: jurnal kas/bank dihapus, piutang kembali seperti sebelum terbit, tanpa log deposit', function () {
    [$ctx, $user, $invoice, $cn] = rfDraft();
    $service = app(CreditNoteService::class);
    $service->issue($cn, $user, ['excess_settlement' => 'refund', 'refund_coa_id' => rfCoa('1112.01')]);

    $service->void($cn->fresh(), 'Customer batal minta uang kembali', $user);

    $ar = AccountReceivable::where('invoice_id', $invoice->id)->first();
    expect($cn->fresh()->status)->toBe('void')->and(rfEntries($cn))->toHaveCount(0)
        ->and((float) $ar->total)->toBe(1332000.0)->and((float) $ar->paid)->toBe(1332000.0)->and((float) $ar->remaining)->toBe(0.0)
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and(DepositLog::where('reference_type', CreditNote::class)->where('reference_id', $cn->id)->count())->toBe(0);
});

it('pratinjau dampak memakai pilihan: refund menyebut akun kas/bank dan jurnalnya Cr kas/bank', function () {
    [$ctx, $user, $invoice, $cn] = rfDraft();
    $bank = ChartOfAccount::find(rfCoa('1112.01'));

    $preview = app(ImpactPreview::class)->creditNoteIssue($cn, CreditNote::SETTLEMENT_REFUND, $bank);
    $default = app(ImpactPreview::class)->creditNoteIssue($cn);

    expect(implode(' ', $preview['lines']))->toContain('dikembalikan ke customer dari 1112.01')
        ->and(collect($preview['data']['journal'])->where('coa_id', $bank->id)->sum('credit'))->toEqual(333000)
        ->and($preview['data']['to_deposit'])->toBe(0.0)
        ->and(implode(' ', $default['lines']))->toContain('menjadi Deposit Customer');
});

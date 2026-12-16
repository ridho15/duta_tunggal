<?php

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\SaleOrder;
use Spatie\Permission\Models\Role;

function cnDisplaySetup($test): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);
    $test->actingAs($ctx['user']);

    return $ctx;
}

function cnMakeInvoice(array $ctx, array $invOverrides, array $arOverrides): Invoice
{
    $so = SaleOrder::create([
        'so_number' => 'SO-TST-' . uniqid(),
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'order_date' => now()->toDateString(),
        'status' => 'completed',
        'total_amount' => $invOverrides['total'],
        'created_by' => $ctx['user']->id,
    ]);

    $inv = Invoice::create(array_merge([
        'invoice_number' => 'INV-TST-' . uniqid(),
        'from_model_type' => SaleOrder::class,
        'from_model_id' => $so->id,
        'sale_order_id' => $so->id,
        'invoice_date' => now()->subDays(10)->toDateString(),
        'due_date' => now()->addDays(20)->toDateString(),
        'cabang_id' => $ctx['cabang']->id,
        'customer_name' => $ctx['customer']->name,
        'subtotal' => $invOverrides['total'],
        'dpp' => $invOverrides['total'],
        'tax' => 0,
        'total' => $invOverrides['total'],
        'status' => Invoice::STATUS_SENT,
    ], $invOverrides));

    AccountReceivable::updateOrCreate(
        ['invoice_id' => $inv->id],
        array_merge([
            'customer_id' => $ctx['customer']->id,
            'cabang_id' => $ctx['cabang']->id,
            'due_date' => $inv->due_date,
            'total' => $inv->total,
            'paid' => 0,
            'remaining' => $inv->total,
            'status' => 'Belum Lunas',
        ], $arOverrides)
    );

    return $inv;
}

it('shows gross, issued credit note, net, and AR remaining on unpaid invoice index and show without mutating invoices.total', function () {
    $ctx = cnDisplaySetup($this);

    $inv = cnMakeInvoice($ctx, [
        'invoice_number' => 'LEGACY-INV-TST-53295',
        'total' => 31331913,
        'status' => Invoice::STATUS_SENT,
    ], [
        'total' => 30971997,
        'paid' => 0,
        'remaining' => 30971997,
        'status' => 'Belum Lunas',
    ]);

    CreditNote::create([
        'credit_note_number' => 'CN-TST-ISSUED-1',
        'type' => CreditNote::TYPE_RETURN,
        'status' => CreditNote::STATUS_ISSUED,
        'invoice_id' => $inv->id,
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'credit_date' => now()->toDateString(),
        'reason' => 'Retur sebagian uji',
        'subtotal' => 359916,
        'total' => 359916,
        'applied_to_ar' => 359916,
        'created_by' => $ctx['user']->id,
    ]);

    // Draft & Void credit notes must NOT reduce displayed net or show as issued
    CreditNote::create([
        'credit_note_number' => 'CN-TST-DRAFT-1',
        'type' => CreditNote::TYPE_RETURN,
        'status' => CreditNote::STATUS_DRAFT,
        'invoice_id' => $inv->id,
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'credit_date' => now()->toDateString(),
        'reason' => 'Retur sebagian draf uji',
        'subtotal' => 100000,
        'total' => 100000,
        'created_by' => $ctx['user']->id,
    ]);

    // 1. Guardrail: invoices.total remains bruto
    expect((float) $inv->fresh()->total)->toBe(31331913.0);

    // 2. Index: KPI uses AR remaining (30.971.997), row displays Bruto, Nota Kredit, Sisa Bersih
    $indexResp = $this->get(route('penjualan.invoices.index'));
    $indexResp->assertOk()
        ->assertViewHas('totalUnpaidAmount', fn ($v) => (float) $v === 30971997.0)
        ->assertSee('LEGACY-INV-TST-53295')
        ->assertSee('Rp 31.331.913')
        ->assertSee('- Rp 359.916')
        ->assertSee('Rp 30.971.997');

    // 3. Show: displays Bruto, Nota Kredit + CN number, Netto, Sudah Dibayar, Sisa Bersih, and Terima Pembayaran
    $showResp = $this->get(route('penjualan.invoices.show', $inv));
    $showResp->assertOk()
        ->assertViewHas('creditNoteTotal', fn ($v) => (float) $v === 359916.0)
        ->assertViewHas('netTotal', fn ($v) => (float) $v === 30971997.0)
        ->assertViewHas('issuedCreditNotes', fn ($c) => $c->pluck('credit_note_number')->all() === ['CN-TST-ISSUED-1'])
        ->assertSee('Total Tagihan (Bruto)')
        ->assertSee('Rp 31.331.913')
        ->assertSee('CN-TST-ISSUED-1')
        ->assertSee('- Rp 359.916')
        ->assertSee('Tagihan Bersih (Netto)')
        ->assertSee('Rp 30.971.997')
        ->assertSee('Sisa Tagihan (Bersih)')
        ->assertSee(route('penjualan.receipts.create', ['invoice_id' => $inv->id]), false);
});

it('hides Terima Pembayaran and shows Rp 0 remaining on paid partially-returned invoice', function () {
    $ctx = cnDisplaySetup($this);

    $inv = cnMakeInvoice($ctx, [
        'invoice_number' => 'LEGACY-INV-TST-54919',
        'total' => 1282000,
        'status' => Invoice::STATUS_PAID,
    ], [
        'total' => 1206000,
        'paid' => 1206000,
        'remaining' => 0,
        'status' => 'Lunas',
    ]);

    CreditNote::create([
        'credit_note_number' => 'CN-TST-ISSUED-2',
        'type' => CreditNote::TYPE_RETURN,
        'status' => CreditNote::STATUS_ISSUED,
        'invoice_id' => $inv->id,
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'credit_date' => now()->toDateString(),
        'reason' => 'Retur sebagian lunas uji',
        'subtotal' => 76000,
        'total' => 76000,
        'applied_to_ar' => 76000,
        'created_by' => $ctx['user']->id,
    ]);

    $showResp = $this->get(route('penjualan.invoices.show', $inv));
    $showResp->assertOk()
        ->assertSee('Total Tagihan (Bruto)')
        ->assertSee('Rp 1.282.000')
        ->assertSee('CN-TST-ISSUED-2')
        ->assertSee('- Rp 76.000')
        ->assertSee('Tagihan Bersih (Netto)')
        ->assertSee('Rp 1.206.000')
        ->assertSee('Sudah Dibayar')
        ->assertSee('Sisa Tagihan (Bersih)')
        ->assertDontSee(route('penjualan.receipts.create', ['invoice_id' => $inv->id]), false);
});

it('treats cancelled invoice as Rp 0 remaining and not overdue on index and show', function () {
    $ctx = cnDisplaySetup($this);

    $inv = cnMakeInvoice($ctx, [
        'invoice_number' => 'INV-TST-CANCEL-1',
        'total' => 500000,
        'due_date' => now()->subDays(5)->toDateString(),
        'status' => 'cancelled',
    ], [
        'total' => 500000,
        'paid' => 0,
        'remaining' => 0,
        'status' => 'Lunas',
    ]);

    $this->get(route('penjualan.invoices.index'))
        ->assertOk()
        ->assertSee('INV-TST-CANCEL-1')
        ->assertSee('Dibatalkan')
        ->assertDontSee('Terlambat')
        ->assertSee('Sisa Bersih: Rp 0');

    $this->get(route('penjualan.invoices.show', $inv))
        ->assertOk()
        ->assertSee('Sisa Tagihan (Bersih)')
        ->assertDontSee(route('penjualan.receipts.create', ['invoice_id' => $inv->id]), false);
});

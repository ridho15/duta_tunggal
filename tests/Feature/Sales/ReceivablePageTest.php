<?php

/** Piutang Customer (7 Des 2026): daftar sisa piutang per customer dan rincian per invoice, termasuk status bayar V1. */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('menampilkan sisa dan lewat tempo per customer, lalu rincian invoice dengan status V1', function () {
    $ctx = stkContext();
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 5000000]);
    $so->forceFill(['legacy_source_name' => 'inventory_cab', 'legacy_legacy_id' => 9270])->saveQuietly();
    $legacy = ctlInvoiceWithAr($ctx, $so, 5000000, 3000000, 'partially_paid', now()->subDays(40)->toDateString());
    $legacy->forceFill(['invoice_number' => 'LEGACY-INV-SO-inventory_cab-9270', 'sale_order_id' => $so->id])->saveQuietly();
    DB::table('legacy_transaction_archives')->insert([
        'source_name' => 'inventory_cab', 'table_name' => 'sales', 'legacy_id' => 9270, 'row_kind' => 'document',
        'payment_status' => 'Lunas', 'created_at' => now(), 'updated_at' => now(),
    ]);
    [$so2] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 2000000]);
    ctlInvoiceWithAr($ctx, $so2, 2000000);

    $owner = ctlUser($ctx, 'Owner');
    $this->actingAs($owner)->get(route('penjualan.piutang.index'))
        ->assertOk()
        ->assertSee($ctx['customer']->name)
        ->assertSee('Rp 5.000.000')       // sisa: 3 jt (V1) + 2 jt
        ->assertSee('Rp 3.000.000')       // lewat tempo
        ->assertSee('1 invoice dari V1')
        ->assertSee('40 hari');

    $this->actingAs($owner)->get(route('penjualan.piutang.show', $ctx['customer']->id))
        ->assertOk()
        ->assertSee('LEGACY-INV-SO-inventory_cab-9270')
        ->assertSee('Telat 40 hari')
        ->assertSee('Lunas')
        ->assertSee('Invoice V2');

    $this->actingAs($owner)->get(route('penjualan.piutang.index', ['q' => 'tidak-ada-customer-ini']))
        ->assertOk()->assertSee('Tidak ada piutang terbuka untuk filter ini.');
});

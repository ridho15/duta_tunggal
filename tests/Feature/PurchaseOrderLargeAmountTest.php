<?php

/** Laporan 12 Des 2026: PO impor bernilai > Rp 10 miliar gagal disimpan (total_amount decimal(20,10)). */

use App\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

it('total PO di atas Rp 10 miliar tersimpan utuh', function () {
    \App\Models\Supplier::factory()->create();
    $po = PurchaseOrder::factory()->create();
    DB::table('purchase_orders')->where('id', $po->id)->update(['total_amount' => '41287500000.00']);

    expect((string) DB::table('purchase_orders')->where('id', $po->id)->value('total_amount'))->toStartWith('41287500000.');
});

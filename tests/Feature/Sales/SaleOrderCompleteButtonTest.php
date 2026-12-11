<?php

/**
 * Keputusan Ko Handy 21 Nov 2026: transaksi SELESAI saat sales menekan tombol "Selesai" di Daftar Penjualan.
 * Syarat default: tidak ada DO yang masih menunggu SJ, dan sudah ada barang yang dikirim.
 */

use App\Models\User;
use App\Support\MenuAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function sjFor($test, array $ctx, $do): void
{
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();
}

it('Selesai ditolak saat DO belum ber-SJ, lalu boleh setelah SJ terbit; tampil di daftar', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 8, ['created_by' => $ctx['user']->id]);
    $do = stkDeliveryOrder($ctx, $so, $item, 8, 'approved');

    $this->actingAs($ctx['user'])->post(route('penjualan.so.complete', $so))->assertSessionHas('error');
    expect($so->fresh()->status)->not->toBe('completed');

    sjFor($this, $ctx, $do);
    $this->get(route('penjualan.so.index', ['tab' => 'semua']))->assertOk()->assertSee('open-modal-complete-so', false);

    expect($so->fresh()->status)->toBe('received');   // semua terkirim -> Diterima, belum Selesai
    $this->post(route('penjualan.so.complete', $so))->assertSessionHas('success');
    expect($so->fresh()->status)->toBe('completed')->and($so->fresh()->completed_at)->not->toBeNull();
});

it('sales lain (bukan pembuat, bukan manager) tidak bisa menekan Selesai', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 4, ['created_by' => $ctx['user']->id]);
    $do = stkDeliveryOrder($ctx, $so, $item, 4, 'approved');
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    sjFor($this, $ctx, $do);

    Role::firstOrCreate(['name' => 'Sales', 'guard_name' => 'web']);
    $other = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $other->assignRole('Sales');
    MenuAccess::flush();

    $this->actingAs($other)->post(route('penjualan.so.complete', $so))->assertSessionHas('error');
    expect($so->fresh()->status)->not->toBe('completed');
});

it('SO yang sudah ber-invoice menampilkan Lihat Invoice, bukan Buat Invoice (SO-00342)', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    stkSetStock($ctx['product'], $ctx['warehouse'], 20);
    [$so, $item] = stkSaleOrder($ctx, 5, ['created_by' => $ctx['user']->id]);
    $do = stkDeliveryOrder($ctx, $so, $item, 5, 'approved');
    sjFor($this, $ctx, $do);
    expect($so->fresh()->status)->toBe('received');

    $buatInvoice = '/>\s*Buat Invoice\s*</';   // tombol baris SO (sidebar memuat "Buat Invoice Penjualan")
    $html = $this->actingAs($ctx['user'])->get(route('penjualan.so.index', ['tab' => 'semua']))->assertOk()->getContent();
    expect(preg_match($buatInvoice, $html))->toBe(1)->and(str_contains($html, 'Lihat Invoice'))->toBeFalse();

    $idr = \App\Models\Currency::query()->first() ?? \App\Models\Currency::create(['name' => 'Rupiah', 'code' => 'IDR', 'symbol' => 'Rp', 'to_rupiah' => 1]);
    $inv = \App\Models\Invoice::withoutEvents(fn () => \App\Models\Invoice::create([
        'invoice_number' => 'INV-UJI-342', 'from_model_type' => \App\Models\SaleOrder::class, 'from_model_id' => $so->id,
        'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'sent',
        'cabang_id' => $ctx['cabang']->id, 'currency_id' => $idr->id, 'subtotal' => 100, 'dpp' => 100, 'tax' => 0, 'total' => 100,
    ]));

    $html = $this->get(route('penjualan.so.index', ['tab' => 'semua']))->assertOk()
        ->assertSee('Lihat Invoice')->assertSee(route('penjualan.invoices.show', $inv->id), false)->getContent();
    expect(preg_match($buatInvoice, $html))->toBe(0);
});

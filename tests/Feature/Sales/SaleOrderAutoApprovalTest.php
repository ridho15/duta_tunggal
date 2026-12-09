<?php

/**
 * Approve otomatis SO (Rey 9 Des 2026): SO yang diajukan langsung Disetujui bila harga & kredit sesuai batas dan grand total
 * <= batas pengaturan, atau SO berasal dari Penawaran yang sudah di-approve. Default nonaktif.
 */

use App\Models\AppSetting;
use App\Models\Currency;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SaleOrder;
use App\Services\SaleOrderAutoApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function autoPayload(array $ctx, float $price, int $qty = 2, array $extra = []): array
{
    $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);

    return array_merge([
        'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'order_date' => now()->toDateString(),
        'tipe_pengiriman' => 'Kirim Langsung', 'currency_id' => $idr->id, 'action' => 'request_approve',
        'items' => [['product_id' => $ctx['product']->id, 'quantity' => $qty, 'unit_price' => $price, 'discount' => 0, 'tax_type' => 'None']],
    ], $extra);
}

function autoContext(): array
{
    $ctx = stkContext();
    $ctx['product']->forceFill(['sell_price' => 10000, 'cost_price' => 6000, 'harga_batas' => 10])->save();   // batas 9.000
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'Bebas'])->save();

    return $ctx;
}

it('nonaktif secara default: SO tetap menunggu approval', function () {
    $ctx = autoContext();
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000))->assertSessionHasNoErrors();

    expect(SaleOrder::first()->status)->toBe('request_approve');
});

it('SO sampai batas nominal langsung Disetujui; di atas batas tetap menunggu approval; draft tidak disentuh', function () {
    $ctx = autoContext();
    AppSetting::set(SaleOrderAutoApproval::KEY_MAX, '50000');

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 5))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    expect($so->status)->toBe('approved')
        ->and($so->approve_by)->toBeNull()
        ->and($so->auto_approved_reason)->toContain('50.000');
    $this->get(route('penjualan.so.show', $so))->assertOk()->assertSee('Disetujui otomatis');

    $this->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 6))->assertSessionHasNoErrors();
    expect(SaleOrder::latest('id')->first()->status)->toBe('request_approve');

    $this->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 1, ['action' => 'draft']))->assertSessionHasNoErrors();
    expect(SaleOrder::latest('id')->first()->status)->toBe('draft');
});

it('customer Kredit yang melewati plafon tetap menunggu approval', function () {
    $ctx = autoContext();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'Kredit', 'kredit_limit' => 10000])->save();
    AppSetting::set(SaleOrderAutoApproval::KEY_MAX, '1000000');

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 5))->assertSessionHasNoErrors();
    expect(SaleOrder::latest('id')->first()->status)->toBe('request_approve');

    $ctx['customer']->forceFill(['kredit_limit' => 100000000])->save();
    $this->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 5))->assertSessionHasNoErrors();
    expect(SaleOrder::latest('id')->first()->status)->toBe('approved');
});

it('SO dari Penawaran yang sudah di-approve langsung Disetujui berapa pun nilainya bila pengaturan aktif', function () {
    $ctx = autoContext();
    $quotation = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_APPROVE]);
    QuotationItem::factory()->create(['quotation_id' => $quotation->id, 'product_id' => $ctx['product']->id, 'quantity' => 2, 'unit_price' => 8500, 'discount' => 0]);

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 8500, 2, ['quotation_id' => $quotation->id]))->assertSessionHasNoErrors();
    expect(SaleOrder::latest('id')->first()->status)->toBe('request_approve');

    AppSetting::set(SaleOrderAutoApproval::KEY_FROM_QUOTATION, '1');
    $quotation2 = Quotation::factory()->create(['customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'status' => Quotation::STATUS_APPROVE]);
    QuotationItem::factory()->create(['quotation_id' => $quotation2->id, 'product_id' => $ctx['product']->id, 'quantity' => 500, 'unit_price' => 8500, 'discount' => 0]);
    $this->post(route('penjualan.so.store'), autoPayload($ctx, 8500, 500, ['quotation_id' => $quotation2->id]))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    expect($so->status)->toBe('approved')->and($so->auto_approved_reason)->toContain($quotation2->quotation_number);
});

it('pengaturan hanya bisa diubah Owner / Super Admin dan menerima format rupiah', function () {
    $ctx = autoContext();
    $ctx['user']->syncRoles([Role::findOrCreate('Owner', 'web')]);
    $sales = \App\Models\User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $sales->assignRole(Role::findOrCreate('Sales', 'web'));

    $this->actingAs($sales)->put(route('settings.approval-rules.auto-so'), ['auto_max' => '1.000.000'])->assertForbidden();

    $this->actingAs($ctx['user'])->put(route('settings.approval-rules.auto-so'), ['auto_max' => '25.000.000', 'auto_from_quotation' => '1'])
        ->assertRedirect(route('settings.approval-rules.index'));
    expect(SaleOrderAutoApproval::maxAmount())->toBe(25000000.0)->and(SaleOrderAutoApproval::fromQuotationEnabled())->toBeTrue();
    $this->get(route('settings.approval-rules.index'))->assertOk()->assertSee('Approve otomatis Sales Order');
});

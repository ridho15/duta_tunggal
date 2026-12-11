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

/**
 * COD (Ko Handy 10 Des 2026, SO-00252/00254): approve otomatis menunggu kasir membuka kunci (saldo titip cukup) lebih dulu.
 * SO COD yang terlanjur disetujui otomatis tanpa verifikasi bisa dibuka kasir lewat Verifikasi Kasir.
 */
it('SO COD tidak disetujui otomatis sebelum verifikasi kasir; setelah kasir verifikasi, sistem approve otomatis', function () {
    $ctx = autoContext();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    AppSetting::set(SaleOrderAutoApproval::KEY_MAX, '1000000');
    $depAcc = \App\Models\ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    \App\Models\Deposit::create([
        'deposit_number' => 'DEP-COD-1', 'from_model_type' => \App\Models\Customer::class, 'from_model_id' => $ctx['customer']->id,
        'amount' => 50000, 'used_amount' => 0, 'remaining_amount' => 50000, 'coa_id' => $depAcc->id, 'status' => 'active', 'created_by' => $ctx['user']->id,
    ]);

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 2))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    expect($so->status)->toBe('request_approve');

    $kasir = \App\Models\User::factory()->create(['cabang_id' => $ctx['user']->cabang_id, 'manage_type' => ['all']]);
    $kasir->assignRole(Role::findByName('Kasir'));
    \App\Support\Access::flush();

    $this->actingAs($kasir)->post(route('penjualan.so.cashier-verify', $so))->assertSessionHas('success');
    $so->refresh();
    expect($so->isCashierApproved())->toBeTrue()
        ->and($so->status)->toBe('approved')
        ->and($so->auto_approved_reason)->not->toBeNull()
        ->and($so->canCreateDeliveryOrder())->toBeTrue();
});

it('SO COD yang terlanjur disetujui otomatis tanpa kasir menampilkan Verifikasi Kasir dan terbuka setelah diverifikasi', function () {
    $ctx = autoContext();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    AppSetting::set(SaleOrderAutoApproval::KEY_MAX, '1000000');
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 2))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    $so->update(['status' => 'approved', 'auto_approved_reason' => 'data lama']);   // kondisi SO-00252 di server

    $kasir = \App\Models\User::factory()->create(['cabang_id' => $ctx['user']->cabang_id, 'manage_type' => ['all']]);
    $kasir->assignRole(Role::findByName('Kasir'));
    \App\Support\Access::flush();

    $this->actingAs($kasir)->get(route('penjualan.so.show', $so))->assertOk()
        ->assertSee('Verifikasi kasir (COD)')->assertSee('Verifikasi Kasir')->assertDontSee('+ Buat DO dari SO ini');

    // Saldo titip kosong: kasir ditolak dengan pesan jelas, SO tetap terkunci.
    $this->actingAs($kasir)->post(route('penjualan.so.cashier-verify', $so))->assertSessionHas('error');
    expect($so->fresh()->isCashierApproved())->toBeFalse();

    $depAcc = \App\Models\ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    \App\Models\Deposit::create([
        'deposit_number' => 'DEP-COD-2', 'from_model_type' => \App\Models\Customer::class, 'from_model_id' => $ctx['customer']->id,
        'amount' => 50000, 'used_amount' => 0, 'remaining_amount' => 50000, 'coa_id' => $depAcc->id, 'status' => 'active', 'created_by' => $ctx['user']->id,
    ]);
    $this->actingAs($kasir)->post(route('penjualan.so.cashier-verify', $so))->assertSessionHas('success');
    expect($so->fresh()->canCreateDeliveryOrder())->toBeTrue();
});

it('daftar SO menandai SO COD yang menunggu kasir, bukan tombol Buat DO', function () {
    $ctx = autoContext();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 2))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    $so->update(['status' => 'approved']);

    $this->get(route('penjualan.so.index'))->assertOk()->assertSee('Tunggu kasir (COD)')->assertSee('Verifikasi Kasir');
    $this->get(route('penjualan.so.show', $so))->assertOk()->assertSee('Tunggu kasir (COD)')->assertDontSee('Siap dibuatkan DO');
});

it('peran duplikat Kasir bisa verifikasi; so:diagnosa menjelaskan SO COD dan nomor LEGACY tanpa mengubah data', function () {
    $ctx = autoContext();
    $ctx['customer']->forceFill(['tipe_pembayaran' => 'COD (Bayar Lunas)'])->save();
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 2))->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    $so->update(['status' => 'approved']);
    $legacySo = SaleOrder::create([
        'so_number' => 'LEGACY-SO-DUA-00056245', 'customer_id' => $ctx['customer']->id, 'order_date' => now()->toDateString(),
        'status' => 'approved', 'tempo_pembayaran' => 0, 'tipe_pengiriman' => 'Kirim Langsung', 'cabang_id' => $ctx['user']->cabang_id,
    ]);

    $this->artisan('so:diagnosa', ['numbers' => [$so->so_number, $legacySo->so_number, 'SO-99999']])
        ->expectsOutputToContain('Menunggu Verifikasi Kasir (tombol di halaman SO). Saldo titip KURANG Rp 20.000')
        ->expectsOutputToContain('LEGACY-SO-DUA-00056245')
        ->expectsOutputToContain('SO-99999: tidak ditemukan.')
        ->assertSuccessful();
    expect($so->fresh()->status)->toBe('approved')->and($so->fresh()->isCashierApproved())->toBeFalse();

    $role = Role::create(['name' => 'Kasir K11', 'guard_name' => 'web']);
    $role->forceFill(['base_role' => 'Kasir'])->save();
    $kasir = \App\Models\User::factory()->create(['cabang_id' => $ctx['user']->cabang_id, 'manage_type' => ['all']]);
    $kasir->assignRole($role);
    \App\Support\Access::flush();

    $this->actingAs($kasir)->post(route('penjualan.so.cashier-verify', $so))
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'Saldo Titip Customer tidak mencukupi'));
});

it('form SO yang terkirim dua kali dengan token sama hanya membuat satu SO (SO-00305/00306)', function () {
    $ctx = autoContext();
    $payload = autoPayload($ctx, 10000, 2, ['submit_token' => 'tok-double-tap']);

    $first = $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), $payload)->assertSessionHasNoErrors();
    $so = SaleOrder::latest('id')->first();
    $first->assertRedirect(route('penjualan.so.show', $so->id));

    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), $payload)
        ->assertRedirect(route('penjualan.so.show', $so->id))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'SO kedua tidak dibuat'));
    expect(SaleOrder::count())->toBe(1);

    // Token baru (form baru) tetap membuat SO baru.
    $this->actingAs($ctx['user'])->post(route('penjualan.so.store'), autoPayload($ctx, 10000, 2, ['submit_token' => 'tok-form-baru']))->assertSessionHasNoErrors();
    expect(SaleOrder::count())->toBe(2);

    $this->get(route('penjualan.so.create'))->assertOk()->assertSee('name="submit_token"', false)->assertSee('data-so-submit', false);
});

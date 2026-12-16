<?php

/**
 * Batalkan Faktur Penjualan (Rey 12 Des 2026): Finance Manager / Owner / Super Admin dengan alasan, jurnal & piutang
 * dibalik, Surat Jalan tidak diubah dan bisa difakturkan ulang dengan nomor faktur yang sama.
 */

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SuratJalan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

function sicSetup($test): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$so, $soItem] = stkSaleOrder($ctx, 10, [], ['tax' => 11, 'tipe_pajak' => 'Eksklusif']);
    $do = stkDeliveryOrder($ctx, $so, $soItem, 10, 'approved');
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();
    $ctx['sj'] = SuratJalan::latest('id')->firstOrFail();

    return $ctx;
}

function sicPayload(array $ctx): array
{
    return [
        'surat_jalan_ids' => [$ctx['sj']->id], 'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(), 'cabang_id' => $ctx['cabang']->id,
    ];
}

function sicInvoice($test): array
{
    $ctx = sicSetup($test);
    $test->post(route('penjualan.invoices.store'), sicPayload($ctx))->assertSessionHasNoErrors();
    $ctx['invoice'] = Invoice::latest('id')->firstOrFail();

    return $ctx;
}

function sicUser(array $ctx, string $role): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $user->assignRole($role);

    return $user;
}

function sicNet(Invoice $inv): array
{
    return JournalEntry::withoutGlobalScopes()
        ->where('source_type', Invoice::class)->where('source_id', $inv->id)
        ->groupBy('coa_id')->select('coa_id', DB::raw('SUM(debit) - SUM(credit) as net'))
        ->pluck('net', 'coa_id')->map(fn ($v) => round((float) $v, 2))->all();
}

it('Finance Manager membatalkan: jurnal netral, piutang hilang, SJ tetap, faktur ulang memakai nomor yang sama', function () {
    $ctx = sicInvoice($this);
    $inv = $ctx['invoice'];
    $number = $inv->invoice_number;
    $sjStatus = $ctx['sj']->fresh()->status;
    expect(AccountReceivable::where('invoice_id', $inv->id)->exists())->toBeTrue();

    $fm = sicUser($ctx, 'Finance Manager');
    $this->actingAs($fm)->post(route('penjualan.invoices.cancel', $inv), ['reason' => 'Salah tanggal, seharusnya 12 Des'])
        ->assertSessionHasNoErrors()->assertRedirect();

    $inv->refresh();
    expect($inv->status)->toBe(Invoice::STATUS_CANCELLED)
        ->and($inv->cancel_reason)->toBe('Salah tanggal, seharusnya 12 Des')
        ->and((int) $inv->cancelled_by)->toBe($fm->id)
        ->and(collect(sicNet($inv))->filter(fn ($v) => abs($v) > 0.009)->all())->toBe([])
        ->and(AccountReceivable::where('invoice_id', $inv->id)->exists())->toBeFalse()
        ->and($ctx['sj']->fresh()->status)->toBe($sjStatus);

    $this->get(route('penjualan.invoices.show', $inv))->assertOk()->assertSee('Dibatalkan')->assertSee('Salah tanggal');

    $this->actingAs($ctx['user'])->post(route('penjualan.invoices.store'), sicPayload($ctx))
        ->assertSessionHasNoErrors();
    $new = Invoice::latest('id')->firstOrFail();
    expect($new->id)->not->toBe($inv->id)
        ->and($new->invoice_number)->toBe($number)
        ->and($inv->fresh()->invoice_number)->toBe($number . '-BATAL');
});

it('menolak peran lain, alasan pendek, faktur yang sudah dibayar, dan periode tertutup', function () {
    $ctx = sicInvoice($this);
    $inv = $ctx['invoice'];

    $this->actingAs(sicUser($ctx, 'Kasir'))->post(route('penjualan.invoices.cancel', $inv), ['reason' => 'Salah tanggal faktur'])
        ->assertForbidden();

    $fm = sicUser($ctx, 'Finance Manager');
    $this->actingAs($fm)->post(route('penjualan.invoices.cancel', $inv), ['reason' => 'salah'])
        ->assertSessionHasErrors('reason', null, 'cancelInvoice');

    AccountReceivable::where('invoice_id', $inv->id)->update(['paid' => 1000]);
    $this->post(route('penjualan.invoices.cancel', $inv), ['reason' => 'Salah tanggal faktur'])
        ->assertSessionHasErrors('reason', null, 'cancelInvoice');
    AccountReceivable::where('invoice_id', $inv->id)->update(['paid' => 0]);

    DB::table('accounting_periods')->insert([
        'period_start' => $inv->invoice_date->copy()->startOfMonth()->toDateString(),
        'period_end' => $inv->invoice_date->copy()->endOfMonth()->toDateString(),
        'status' => 'closed', 'cabang_id' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->post(route('penjualan.invoices.cancel', $inv), ['reason' => 'Salah tanggal faktur'])
        ->assertSessionHasErrors('reason', null, 'cancelInvoice');

    expect($inv->fresh()->status)->not->toBe(Invoice::STATUS_CANCELLED);
});

it('mencegah faktur ulang Surat Jalan ketika invoice dibatalkan akibat CustomerReturn penuh', function () {
    $ctx = sicInvoice($this);
    $inv = $ctx['invoice'];
    $sj = $ctx['sj'];
    $number = $inv->invoice_number;

    \App\Models\CustomerReturn::create([
        'return_number' => 'CR-TEST-0001',
        'invoice_id' => $inv->id,
        'customer_id' => $ctx['customer']->id,
        'cabang_id' => $ctx['cabang']->id,
        'warehouse_id' => $ctx['warehouse']->id,
        'return_date' => now()->toDateString(),
        'reason' => 'Retur penuh test',
        'status' => \App\Models\CustomerReturn::STATUS_COMPLETED,
    ]);
    // Simulasi CustomerReturnService:550 yang mengeset invoice->status = cancelled tanpa cancelled_at
    $inv->forceFill(['status' => Invoice::STATUS_CANCELLED])->saveQuietly();

    expect($sj->fresh()->isInvoiced())->toBeTrue();

    $this->actingAs($ctx['user'])
        ->get(route('penjualan.invoices.create'))
        ->assertOk()
        ->assertDontSee($sj->sj_number);

    $this->actingAs($ctx['user'])
        ->post(route('penjualan.invoices.store'), sicPayload($ctx))
        ->assertSessionHasErrors('surat_jalan_ids');

    expect(Invoice::where('from_model_type', SuratJalan::class)->where('from_model_id', $sj->id)->count())->toBe(1)
        ->and($inv->fresh()->invoice_number)->toBe($number);
});
